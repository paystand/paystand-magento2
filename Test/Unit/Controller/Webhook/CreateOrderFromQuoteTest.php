<?php

namespace PayStand\PayStandMagento\Test\Unit\Controller\Webhook;

use PayStand\PayStandMagento\Controller\Webhook\Paystand;
use PayStand\PayStandMagento\Helper\CaptureSnapshot;
use PayStand\PayStandMagento\Helper\QuoteShipping;
use PayStand\PayStandMagento\Model\Directpost;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PayStand\PayStandMagento\Model\PaystandPaymentReader;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

/**
 * Tests for Paystand::createOrderFromQuote(), the server-side fallback that places the
 * order for a paid quote that has none. The real method runs; only findOrder and the
 * Paystand status read are stubbed.
 */
class CreateOrderFromQuoteTest extends TestCase
{
    /** @var Paystand|MockObject */
    private $controller;

    /** @var LockManagerInterface|MockObject */
    private $lockManagerMock;

    /** @var CartRepositoryInterface|MockObject */
    private $cartRepositoryMock;

    /** @var CartManagementInterface|MockObject */
    private $cartManagementMock;

    /** @var OrderRepositoryInterface|MockObject */
    private $orderRepositoryMock;

    /** @var CaptureSnapshot|MockObject */
    private $captureSnapshotMock;

    /** @var QuoteShipping|MockObject */
    private $quoteShippingMock;

    protected function setUp(): void
    {
        $this->lockManagerMock = $this->getMockBuilder(LockManagerInterface::class)
            ->getMockForAbstractClass();

        $this->cartRepositoryMock = $this->getMockBuilder(CartRepositoryInterface::class)
            ->getMockForAbstractClass();

        $this->cartManagementMock = $this->getMockBuilder(CartManagementInterface::class)
            ->getMockForAbstractClass();

        $this->orderRepositoryMock = $this->getMockBuilder(OrderRepositoryInterface::class)
            ->getMockForAbstractClass();

        // Keep createOrderFromQuote REAL; stub the DB-backed findOrder and the
        // Paystand status read, which answers null (not read) unless a test says.
        $this->controller = $this->getMockBuilder(Paystand::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOrder', 'fetchPaystandPaymentStatus'])
            ->getMock();

        $this->set('_logger',          $this->getMockBuilder(LoggerInterface::class)->getMockForAbstractClass());
        $this->captureSnapshotMock = $this->getMockBuilder(CaptureSnapshot::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->quoteShippingMock = $this->getMockBuilder(QuoteShipping::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->set('quoteShipping',    $this->quoteShippingMock);
        $this->set('captureSnapshot',  $this->captureSnapshotMock);
        $this->set('lockManager',      $this->lockManagerMock);
        $this->set('cartRepository',   $this->cartRepositoryMock);
        $this->set('cartManagement',   $this->cartManagementMock);
        $this->set('_orderRepository', $this->orderRepositoryMock);
        $quoteAccess = $this->getMockBuilder(\PayStand\PayStandMagento\Helper\QuoteAccess::class)
            ->disableOriginalConstructor()
            ->getMock();
        $quoteAccess->method('resolveQuoteCustomerEmail')->willReturnCallback(function ($quote) {
            $email = strtolower(trim((string)$quote->getCustomerEmail()));
            if ($email !== '') {
                return $email;
            }
            $billing = $quote->getBillingAddress();
            if ($billing) {
                $email = strtolower(trim((string)$billing->getEmail()));
                if ($email !== '') {
                    return $email;
                }
            }
            $shipping = $quote->getShippingAddress();
            if ($shipping) {
                return strtolower(trim((string)$shipping->getEmail()));
            }
            return '';
        });
        $quoteAccess->method('orderBelongsToQuote')->willReturn(true);
        $this->set('quoteAccess', $quoteAccess);
    }

    public function testCreateOrderFromQuoteRefusesPaymentOlderThanForeignOrder(): void
    {
        $this->set('ignoredForeignOrder', $this->buildDatedOrder(7, 'W001402385', '2026-11-23 16:40:16'));
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $result = $this->invoke($this->buildInitialQuote(42), 'posted', 'pay-foreign', '2026-11-20T10:00:00.000Z');

        $this->assertNull($result);
        $this->assertSame(
            'payment predates a foreign order on shared quote_id',
            $this->read('lastRescueFailure')['message']
        );
    }

    public function testCreateOrderFromQuoteRefusesUndatedPaymentAfterForeignOrder(): void
    {
        $this->set('ignoredForeignOrder', $this->buildDatedOrder(7, 'W001402385', '2026-11-23 16:40:16'));
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($this->buildInitialQuote(42), 'posted', 'pay-foreign'));
    }

    /**
     * @dataProvider paymentPostdatesOrderProvider
     */
    public function testPaymentPostdatesOrder(string $paymentCreated, string $orderCreated, bool $expected): void
    {
        $json = json_decode(json_encode(['resource' => ['created' => $paymentCreated]]));
        $order = $this->buildDatedOrder(7, 'W001402385', $orderCreated);
        $method = new \ReflectionMethod(Paystand::class, 'paymentPostdatesOrder');
        $method->setAccessible(true);

        $this->assertSame($expected, $method->invoke($this->controller, $json, $order));
    }

    public static function paymentPostdatesOrderProvider(): array
    {
        return [
            'payment after order'  => ['2026-12-07T18:00:00.000Z', '2026-11-23 16:40:16', true],
            'payment before order' => ['2026-11-20T10:00:00.000Z', '2026-11-23 16:40:16', false],
            'no payment date'      => ['', '2026-11-23 16:40:16', false],
            'no order date'        => ['2026-12-07T18:00:00.000Z', '', false],
        ];
    }

    public function testAcceptFoundOrderKeepsPriorOrderWhenPaymentAlreadySettled(): void
    {
        $quote = $this->buildInitialQuote(42);
        $order = $this->buildOrder(7, 'W001402385');

        $quoteAccess = $this->getMockBuilder(\PayStand\PayStandMagento\Helper\QuoteAccess::class)
            ->disableOriginalConstructor()
            ->getMock();
        $quoteAccess->method('orderBelongsToQuote')->willReturn(false);
        $quoteAccess->method('orderCarriesPaymentId')->with($order, 'pay-prior')->willReturn(true);
        $quoteAccess->expects($this->once())
            ->method('reportForeignOrder')
            ->with($quote, $order, 'webhook quote ID prior payment');
        $this->set('quoteAccess', $quoteAccess);
        $this->set('currentDeliveryPaymentId', 'pay-prior');
        $this->set('ignoredForeignOrder', null);

        $method = new \ReflectionMethod(Paystand::class, 'acceptFoundOrder');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($this->controller, $order, $quote, 'quote ID'));
        $this->assertNull($this->read('ignoredForeignOrder'));
    }

    public function testAcceptFoundOrderIgnoresForeignOrderWithoutMatchingPayment(): void
    {
        $quote = $this->buildInitialQuote(42);
        $order = $this->buildOrder(7, 'W001402385');

        $quoteAccess = $this->getMockBuilder(\PayStand\PayStandMagento\Helper\QuoteAccess::class)
            ->disableOriginalConstructor()
            ->getMock();
        $quoteAccess->method('orderBelongsToQuote')->willReturn(false);
        $quoteAccess->method('orderCarriesPaymentId')->willReturn(false);
        $quoteAccess->expects($this->once())
            ->method('reportForeignOrder')
            ->with($quote, $order, 'webhook quote ID');
        $this->set('quoteAccess', $quoteAccess);
        $this->set('currentDeliveryPaymentId', 'pay-other');
        $this->set('ignoredForeignOrder', null);

        $method = new \ReflectionMethod(Paystand::class, 'acceptFoundOrder');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke($this->controller, $order, $quote, 'quote ID'));
        $this->assertSame($order, $this->read('ignoredForeignOrder'));
    }

    /**
     * placeOrder collects totals itself. A second collect could clear the shipping method.
     */
    public function testDoesNotRecollectTotalsBeforePlacingOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([]);
        $reloaded->expects($this->never())->method('collectTotals');
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote));
    }

    public function testReturnsNullWhenQuoteHasNoId(): void
    {
        $quote = $this->buildInitialQuote(0);
        $this->lockManagerMock->expects($this->never())->method('lock');

        $this->assertNull($this->invoke($quote));
    }

    public function testLockNotAcquiredFallsBackToSearchOnly(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(false);

        $order = $this->buildOrder(7, 'W000000007');
        $this->controller->method('findOrder')->willReturn($order);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertSame($order, $this->invoke($quote));
    }

    public function testExistingOrderShortCircuitsWithoutPlacing(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->lockManagerMock->expects($this->once())->method('unlock');

        $order = $this->buildOrder(7, 'W000000007');
        $this->controller->method('findOrder')->willReturn($order);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertSame($order, $this->invoke($quote));
    }

    /**
     * The browser placed the order first. Return that order and do not place a second one.
     */
    public function testInactiveConvertedQuoteReturnsRacingOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote(['active' => false]);
        $reloaded->expects($this->never())->method('setIsActive');
        $this->cartRepositoryMock->method('get')->with(42)->willReturn($reloaded);

        $order = $this->buildOrder(7, 'W000000007');
        $this->controller->method('findOrder')->willReturnOnConsecutiveCalls(null, $order);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertSame($order, $this->invoke($quote));
    }

    /**
     * An inactive quote with a recorded payment and no order is reactivated and placed.
     */
    public function testInactiveUnconvertedPaidQuoteIsReactivatedAndPlaced(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'active'        => false,
            'items'         => 2,
            'customerEmail' => 'shopper@example.com',
            'paystandPaymentId' => 'pay-abc123',
        ]);
        $reloaded->expects($this->once())->method('setIsActive')->with(true);
        $this->cartRepositoryMock->method('get')->with(42)->willReturn($reloaded);

        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->with(42)->willReturn(77);
        $this->orderRepositoryMock->method('get')->with(77)->willReturn($order);

        $this->assertSame($order, $this->invoke($quote));
    }

    /**
     * With no payment marker and no webhook payment id, the quote was deactivated for
     * another reason (cart merge, expiry, admin hold) and stays inactive.
     */
    public function testInactiveQuoteWithNoPaymentEvidenceIsNotReactivated(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'active'            => false,
            'paystandPaymentId' => null,
        ]);
        $reloaded->expects($this->never())->method('setIsActive');
        $this->cartRepositoryMock->method('get')->with(42)->willReturn($reloaded);

        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        // No marker on the quote and no payment id on the webhook.
        $this->assertNull($this->invoke($quote, 'posted', ''));
    }

    /**
     * The webhook's own payment id suffices when the quote marker is missing.
     */
    public function testInactiveQuoteIsRescuedOnWebhookPaymentAloneWithoutMarker(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'active'            => false,
            'paystandPaymentId' => null,
        ]);
        $reloaded->expects($this->once())->method('setIsActive')->with(true);
        $this->cartRepositoryMock->method('get')->with(42)->willReturn($reloaded);

        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->with(42)->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote));
    }

    /**
     * execute() admits 'failed' for order-state updates, so this method re-checks.
     */
    public function testFailedPaymentNeverCreatesOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->expects($this->never())->method('lock');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'failed'));
    }

    /**
     * The webhook sends 'processing' while a capture settles. Invoicing waits for updateOrderOn.
     */
    public function testProcessingPaymentCreatesOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->cartRepositoryMock->method('get')->willReturn($this->buildReloadedQuote([]));
        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote, 'processing'));
    }

    /**
     * 'canceled' maps to STATE_CANCELED, so it never creates an order.
     */
    public function testCanceledPaymentNeverCreatesOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->expects($this->never())->method('lock');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'canceled'));
    }

    /**
     * newOrderStatus() compares loosely, and '' == null is true in PHP.
     */
    public function testMissingPaymentStatusDoesNotCreateOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->expects($this->never())->method('lock');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, ''));
    }

    public function testPaidStatusCreatesOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->cartRepositoryMock->method('get')->willReturn($this->buildReloadedQuote([]));
        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote, 'paid'));
    }

    public function testEmptyQuoteReturnsNull(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote(['items' => 0]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote));
    }

    public function testNoResolvableEmailReturnsNullWithoutPlacing(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'customerEmail' => null,
            'billingEmail'  => null,
            'shippingEmail' => null,
        ]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote));
    }

    public function testGuestEmailRecoveredFromBillingAddress(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'customerEmail' => null,
            'billingEmail'  => 'guest@example.com',
        ]);
        $reloaded->expects($this->once())->method('setCustomerEmail')->with('guest@example.com');
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->with(42)->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote));
    }

    public function testGuestEmailRecoveredFromShippingAddressWhenBillingMissing(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'customerEmail' => null,
            'billingEmail'  => null,
            'shippingEmail' => 'shipping-guest@example.com',
        ]);
        $reloaded->expects($this->once())->method('setCustomerEmail')->with('shipping-guest@example.com');
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->with(42)->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote));
    }

    public function testMissingPaymentMethodIsBackfilled(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote(['paymentMethod' => null]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $payment = $reloaded->getPayment();
        $payment->expects($this->once())->method('setMethod')->with(Directpost::METHOD_CODE);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote));
    }

    public function testPlaceOrderThrowableReturnsNullAndUnlocks(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->lockManagerMock->expects($this->once())->method('unlock');

        $reloaded = $this->buildReloadedQuote([]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->method('placeOrder')
            ->willThrowException(new \RuntimeException('gateway exploded'));

        $this->assertNull($this->invoke($quote));
    }

    /**
     * A reactivation whose placement failed must be undone.
     */
    public function testReactivationIsRolledBackWhenPlaceOrderFails(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'active'            => false,
            'paystandPaymentId' => 'pay-abc123',
        ]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->method('placeOrder')
            ->willThrowException(new \RuntimeException('gateway exploded'));

        // Reactivated on the way in, then restored on the failure path.
        $reloaded->expects($this->exactly(2))
            ->method('setIsActive')
            ->willReturnCallback(function ($active) use ($reloaded) {
                static $calls = 0;
                $this->assertSame($calls === 0, $active, 'setIsActive(true) then setIsActive(false)');
                $calls++;
                return $reloaded;
            });

        $this->assertNull($this->invoke($quote));
    }

    /**
     * After placeOrder commits, the quote copy is stale. A later throw must not roll it back.
     */
    public function testReactivationIsNotRolledBackAfterPlaceOrderCommitted(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'active'            => false,
            'paystandPaymentId' => 'pay-abc123',
        ]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        // placeOrder commits, then the order reload throws.
        $this->cartManagementMock->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')
            ->willThrowException(new \RuntimeException('order reload failed'));

        // Reactivated on the way in and not reset afterwards.
        $reloaded->expects($this->once())->method('setIsActive')->with(true);

        $this->assertNull($this->invoke($quote));
    }

    /**
     * The rollback undoes only our own change, so an already active quote stays active.
     */
    public function testActiveQuoteIsNotDeactivatedWhenPlaceOrderFails(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote(['active' => true]);
        $reloaded->expects($this->never())->method('setIsActive');
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->method('placeOrder')
            ->willThrowException(new \RuntimeException('gateway exploded'));

        $this->assertNull($this->invoke($quote));
    }

    /**
     * A card can fail seconds after its processing delivery, and the delivery the
     * rescue holds still says processing. No order is placed. The payment id
     * savepaymentdata stored is cleared, and only when the row still holds
     * this payment, so the shopper can pay again.
     *
     * @dataProvider stoppedPaymentStatuses
     */
    public function testProcessingDeliveryForAStoppedPaymentPlacesNoOrder(string $current): void
    {
        $tableName = null;
        $cleared = null;
        $where = null;
        $connection = $this->quoteConnection(
            ['paystand_payment_id' => 'pay-test-123', 'paystand_capture_status' => null],
            function ($table, $data, $conditions) use (&$tableName, &$cleared, &$where) {
                $tableName = $table;
                $cleared = $data;
                $where = $conditions;
                return 1;
            }
        );
        $resource = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getConnection', 'getMainTable'])
            ->getMock();
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('quote');

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getResource', 'getData', 'setData'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getResource')->willReturn($resource);
        $quote->method('getData')->willReturnCallback(function ($key = '') {
            return $key === 'paystand_payment_id' ? 'pay-test-123' : 'processing';
        });
        $memory = [];
        $quote->expects($this->exactly(3))->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$memory, $quote) {
                $memory[$key] = $value;
                return $quote;
            }
        );

        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->lockManagerMock->expects($this->once())->method('unlock');
        $this->cartRepositoryMock->expects($this->never())->method('save');
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->expects($this->once())->method('fetchPaystandPaymentStatus')
            ->with('pay-test-123')
            ->willReturn($current);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'processing'));

        $failure = $this->read('lastRescueFailure');
        $this->assertTrue($failure['paymentFailed']);
        $this->assertFalse($failure['terminal']);
        $this->assertStringContainsString($current, $failure['message']);
        $this->assertStringContainsString('cleared the payment id', $failure['message']);
        $this->assertSame('quote', $tableName);
        $this->assertSame(
            [
                'paystand_payment_id' => null,
                'paystand_capture_status' => null,
                'paystand_capture_snapshot' => null,
            ],
            $cleared
        );
        $this->assertSame(42, $where['entity_id = ?']);
        $this->assertSame('pay-test-123', $where['paystand_payment_id = ?']);
        $this->assertContains(
            "paystand_capture_status IS NULL OR paystand_capture_status IN ('', 'processing')",
            $where
        );
        $this->assertNull($memory['paystand_payment_id']);
        $this->assertNull($memory['paystand_capture_status']);
        $this->assertNull($memory['paystand_capture_snapshot']);
    }

    /**
     * The row holds a different payment. That id stays, and the in-memory quote
     * is not wiped.
     */
    public function testStoppedPaymentDoesNotClearADifferentPaymentId(): void
    {
        $connection = $this->quoteConnection(
            ['paystand_payment_id' => 'pay-other', 'paystand_capture_status' => 'paid'],
            null
        );
        $resource = $this->quoteResource($connection);

        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getResource', 'setData'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getResource')->willReturn($resource);
        $quote->expects($this->never())->method('setData');

        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->method('fetchPaystandPaymentStatus')->willReturn('failed');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'processing'));

        $failure = $this->read('lastRescueFailure');
        $this->assertTrue($failure['paymentFailed']);
        $this->assertStringNotContainsString('cleared the payment id', $failure['message']);
    }

    /**
     * Payment A is the stored id. Payment B has already written paid and a
     * snapshot onto that same row. A's failed read must not clear B's markers.
     */
    public function testStoppedPaymentDoesNotClearAPaidCapture(): void
    {
        $connection = $this->quoteConnection(
            ['paystand_payment_id' => 'pay-test-123', 'paystand_capture_status' => 'paid'],
            null
        );
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getResource', 'setData'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getResource')->willReturn($this->quoteResource($connection));
        $quote->expects($this->never())->method('setData');

        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->method('fetchPaystandPaymentStatus')->willReturn('failed');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'processing'));
        $this->assertStringNotContainsString('cleared the payment id', $this->read('lastRescueFailure')['message']);
    }

    /**
     * The browser placed the order while the status read was in flight. The
     * failed read must keep that order and must not clear the quote.
     */
    public function testFailedReadDoesNotClearAQuoteThatAlreadyHasAnOrder(): void
    {
        $connection = $this->quoteConnection(
            ['paystand_payment_id' => 'pay-test-123', 'paystand_capture_status' => null],
            null
        );
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getResource'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getResource')->willReturn($this->quoteResource($connection));

        $order = $this->buildOrder(7, 'W000000007');
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->controller->method('findOrder')->willReturnOnConsecutiveCalls(null, $order);
        $this->controller->method('fetchPaystandPaymentStatus')->willReturn('failed');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertSame($order, $this->invoke($quote, 'processing'));
    }

    /**
     * A failed clear must not place the order. The cart can stay locked, and
     * the failure is logged.
     */
    public function testStoppedPaymentStillPlacesNoOrderWhenTheClearFails(): void
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getResource'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getResource')->willThrowException(new \RuntimeException('quote table unavailable'));

        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->method('fetchPaystandPaymentStatus')->willReturn('failed');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'processing'));

        $failure = $this->read('lastRescueFailure');
        $this->assertTrue($failure['paymentFailed']);
        $this->assertStringNotContainsString('cleared the payment id', $failure['message']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function stoppedPaymentStatuses(): array
    {
        return [
            'failed'   => ['failed'],
            'canceled' => ['canceled'],
        ];
    }

    /**
     * A bank payment stays in processing for days and must still get its order.
     * A status that cannot be read keeps the old behaviour.
     *
     * @dataProvider livePaymentStatuses
     */
    public function testProcessingDeliveryForALivePaymentPlacesTheOrder(?string $current): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->cartRepositoryMock->method('get')->willReturn($this->buildReloadedQuote([]));
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->expects($this->once())->method('fetchPaystandPaymentStatus')->willReturn($current);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote, 'processing'));
        $this->assertNull($this->read('lastRescueFailure'));
    }

    /**
     * @return array<string, array{0: string|null}>
     */
    public static function livePaymentStatuses(): array
    {
        return [
            'still processing' => ['processing'],
            'posted since'     => ['posted'],
            'paid since'       => ['paid'],
            'other status'     => ['created'],
            'status not read'  => [null],
        ];
    }

    public function testStatusReadThatThrowsPlacesTheOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->cartRepositoryMock->method('get')->willReturn($this->buildReloadedQuote([]));
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->method('fetchPaystandPaymentStatus')
            ->willThrowException(new \RuntimeException('Operation timed out'));

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote, 'processing'));
    }

    /**
     * A captured delivery cannot be stale in the way that matters, so it costs
     * no extra call.
     *
     * @dataProvider capturedDeliveryStatuses
     */
    public function testCapturedDeliverySkipsTheStatusRead(string $delivery): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $this->cartRepositoryMock->method('get')->willReturn($this->buildReloadedQuote([]));
        $this->controller->method('findOrder')->willReturn(null);
        $this->controller->expects($this->never())->method('fetchPaystandPaymentStatus');

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->expects($this->once())->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->assertSame($order, $this->invoke($quote, $delivery));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function capturedDeliveryStatuses(): array
    {
        return [
            'posted' => ['posted'],
            'paid'   => ['paid'],
        ];
    }

    /**
     * The browser can place the order while the status read is in flight.
     * The rescue must use that order and must not place a second one.
     */
    public function testOrderPlacedDuringTheStatusReadIsNotPlacedAgain(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $order = $this->buildOrder(7, 'W000000007');
        $this->controller->method('findOrder')->willReturnOnConsecutiveCalls(null, $order);
        $this->controller->expects($this->once())->method('fetchPaystandPaymentStatus')->willReturn('processing');
        $this->cartManagementMock->expects($this->never())->method('placeOrder');
        $this->cartRepositoryMock->expects($this->never())->method('get');

        $this->assertSame($order, $this->invoke($quote, 'processing'));
    }

    public function testExistingOrderSkipsTheStatusRead(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $order = $this->buildOrder(7, 'W000000007');
        $this->controller->method('findOrder')->willReturn($order);
        $this->controller->expects($this->never())->method('fetchPaystandPaymentStatus');

        $this->assertSame($order, $this->invoke($quote, 'processing'));
    }

    public function testStatusReadSendsTheTokenAndCustomerIdToTheLiveApi(): void
    {
        $curl = $this->statusCurl(200, '{"id":"pay-1","status":"Failed"}');
        $curl->expects($this->once())->method('setHeaders')->with($this->callback(
            function (array $headers): bool {
                return $headers['Authorization'] === 'Bearer tok-1'
                    && $headers['x-customer-id'] === 'cust-1';
            }
        ));
        $curl->expects($this->once())->method('setTimeout')->with(PaystandPaymentReader::TIMEOUT_SECONDS);
        $curl->expects($this->once())->method('get')->with('https://api.paystand.com/v3/payments/pay-1');

        $this->assertSame('failed', $this->readStatus($curl, 'pay-1'));
    }

    public function testStatusReadUsesTheSandboxApi(): void
    {
        $curl = $this->statusCurl(200, '{"id":"pay-1","status":"processing"}');
        $curl->expects($this->once())->method('get')->with('https://api.paystand.co/v3/payments/pay-1');

        $this->assertSame('processing', $this->readStatus($curl, 'pay-1', true));
    }

    public function testStatusReadEncodesThePaymentId(): void
    {
        $curl = $this->statusCurl(200, '{"id":"pay/1?x","status":"failed"}');
        $curl->expects($this->once())->method('get')->with('https://api.paystand.com/v3/payments/pay%2F1%3Fx');

        $this->assertSame('failed', $this->readStatus($curl, 'pay/1?x'));
    }

    /**
     * @dataProvider unusableStatusResponses
     */
    public function testStatusReadReturnsNullForAnUnusableResponse(int $httpStatus, string $body): void
    {
        $this->assertNull($this->readStatus($this->statusCurl($httpStatus, $body), 'pay-1'));
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function unusableStatusResponses(): array
    {
        return [
            'refused'             => [401, '{"error":{"code":"unauthorized"}}'],
            'server error'        => [500, '{"id":"pay-1","status":"failed"}'],
            'error body'          => [200, '{"error":{"code":"not_found"}}'],
            'no status'           => [200, '{"id":"pay-1"}'],
            'status not a string' => [200, '{"id":"pay-1","status":3}'],
            'blank status'        => [200, '{"id":"pay-1","status":" "}'],
            'another payment'     => [200, '{"id":"pay-2","status":"failed"}'],
            'not json'            => [200, '<html>Bad gateway</html>'],
        ];
    }

    public function testStatusReadLogsTheHttpStatusWhenPaystandRefuses(): void
    {
        $logger = $this->getMockBuilder(\Psr\Log\LoggerInterface::class)->getMockForAbstractClass();
        $logger->expects($this->once())->method('warning')->with($this->callback(function ($message) {
            return is_string($message) && str_contains($message, 'http_401');
        }));

        $this->assertNull($this->readStatus(
            $this->statusCurl(401, '{"error":{"code":"unauthorized"}}'),
            'pay-1',
            false,
            'tok-1',
            $logger
        ));
    }

    public function testStatusReadNeedsAToken(): void
    {
        $this->assertNull($this->readStatus(null, 'pay-1', false, null));
    }

    public function testStatusReadNeedsAPaymentId(): void
    {
        $this->assertNull($this->readStatus(null, ''));
    }

    /**
     * Calls the protected createOrderFromQuote(). A $paymentId of '' means the webhook has none.
     *
     * @param Quote|MockObject $quote
     * @return Order|null
     */
    private function invoke($quote, string $status = 'posted', string $paymentId = 'pay-test-123', string $created = '')
    {
        $resource = ['status' => $status];
        if ($paymentId !== '') {
            $resource['id'] = $paymentId;
        }
        if ($created !== '') {
            $resource['created'] = $created;
        }
        $json = json_decode(json_encode(['resource' => $resource]));
        $method = new \ReflectionMethod(Paystand::class, 'createOrderFromQuote');
        $method->setAccessible(true);
        return $method->invoke($this->controller, $quote, $json);
    }

    /**
     * placeOrder recollects totals and reapplies cart price rules. The rescue records the
     * capture markers itself, or the discount the shopper paid can drop from the order.
     *
     * @dataProvider capturedStatusProvider
     */
    public function testCaptureMarkersAreRecordedBeforePlacingOrder(string $status): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote(['paystandPaymentId' => null]);
        $written = [];
        $reloaded->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$written, $reloaded) {
                $written[$key] = $value;
                return $reloaded;
            }
        );
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->invoke($quote, $status, 'pay-webhook-999');

        $this->assertSame($status, $written['paystand_capture_status'] ?? null);
        $this->assertSame('pay-webhook-999', $written['paystand_payment_id'] ?? null);
    }

    public static function capturedStatusProvider(): array
    {
        return [
            'card capture posts'  => ['posted'],
            'settled payment'     => ['paid'],
            'ach still processing' => ['processing'],
        ];
    }

    /**
     * placeOrder reloads the quote from the database, so the markers must be saved first.
     */
    public function testMarkersAreSavedBeforePlaceOrderIsCalled(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $sequence = [];
        $reloaded->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$sequence, $reloaded) {
                if ($key === 'paystand_capture_status') {
                    $sequence[] = 'stamp';
                }
                return $reloaded;
            }
        );
        $this->cartRepositoryMock->method('save')->willReturnCallback(
            function () use (&$sequence) {
                $sequence[] = 'save';
            }
        );
        $this->cartManagementMock->method('placeOrder')->willReturnCallback(
            function () use (&$sequence) {
                $sequence[] = 'placeOrder';
                return 77;
            }
        );
        $this->orderRepositoryMock->method('get')->willReturn($this->buildOrder(77, 'W000000077'));

        $this->invoke($quote, 'posted', 'pay-webhook-999');

        $this->assertSame(['stamp', 'save', 'placeOrder'], $sequence);
    }

    public function testCaptureSnapshotIsRecordedBeforePlaceOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->captureSnapshotMock->expects($this->once())->method('copyPaidRecollectAndStamp')
            ->with($reloaded, 'webhook-createorder', CaptureSnapshot::SOURCE_RESCUE);

        $this->cartRepositoryMock->method('save')->willReturn(null);
        $this->cartManagementMock->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($this->buildOrder(77, 'W000000077'));

        $this->invoke($quote, 'posted', 'pay-webhook-999');
    }

    public function testRecollectThenStampThenSaveThenPlaceOrder(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $reloaded = $this->buildReloadedQuote([]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $sequence = [];
        $this->captureSnapshotMock->expects($this->once())->method('copyPaidRecollectAndStamp')
            ->with($reloaded, 'webhook-createorder')
            ->willReturnCallback(function () use (&$sequence) {
                $sequence[] = 'stamp';
            });
        $this->cartRepositoryMock->method('save')->willReturnCallback(function () use (&$sequence) {
            $sequence[] = 'save';
        });
        $this->cartManagementMock->method('placeOrder')->willReturnCallback(function () use (&$sequence) {
            $sequence[] = 'placeOrder';
            return 77;
        });
        $this->orderRepositoryMock->method('get')->willReturn($this->buildOrder(77, 'W000000077'));

        $this->invoke($quote, 'posted', 'pay-webhook-999');

        $this->assertSame(['stamp', 'save', 'placeOrder'], $sequence);
    }

    /**
     * ACH often arrives as processing and placeOrder still runs, so that path also writes
     * the markers and the snapshot, marked as rescue-stamped.
     */
    public function testProcessingRescueRecordsCaptureMarkers(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote(['paystandPaymentId' => null]);
        $written = [];
        $reloaded->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$written, $reloaded) {
                $written[$key] = $value;
                return $reloaded;
            }
        );
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->captureSnapshotMock->expects($this->once())->method('copyPaidRecollectAndStamp')
            ->with($reloaded, 'webhook-createorder', CaptureSnapshot::SOURCE_RESCUE);

        $order = $this->buildOrder(77, 'W000000077');
        $this->cartManagementMock->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($order);

        $this->invoke($quote, 'processing', 'pay-webhook-999');

        $this->assertSame('processing', $written['paystand_capture_status'] ?? null);
        $this->assertSame('pay-webhook-999', $written['paystand_payment_id'] ?? null);
    }

    /**
     * The quote copy was loaded before a 20s wait, and the browser can record the payment
     * meanwhile. The row's status must count, or the refuse check skips a changed cart.
     *
     * @dataProvider statusRecordedSinceLoadProvider
     */
    public function testStatusRecordedSinceTheQuoteLoadedIsKept(
        ?string $loaded,
        ?string $persisted,
        string $event,
        string $expected
    ): void {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([
            'paystandPaymentId'      => null,
            'paystandCaptureStatus'  => $loaded,
            'persistedCaptureStatus' => $persisted,
        ]);
        $written = [];
        $reloaded->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$written, $reloaded) {
                $written[$key] = $value;
                return $reloaded;
            }
        );
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->method('placeOrder')->willReturn(77);
        $this->orderRepositoryMock->method('get')->willReturn($this->buildOrder(77, 'W000000077'));

        $this->invoke($quote, $event, 'pay-webhook-999');

        $this->assertSame($expected, $written['paystand_capture_status'] ?? null);
    }

    public static function statusRecordedSinceLoadProvider(): array
    {
        return [
            'browser recorded paid after the copy loaded' => [null, 'paid', 'processing', 'paid'],
            'browser recorded posted over a processing copy' => ['processing', 'posted', 'processing', 'posted'],
            'nothing recorded since the copy loaded' => [null, null, 'processing', 'processing'],
            'the event is further along than the row' => [null, 'processing', 'posted', 'posted'],
        ];
    }

    /**
     * The copy is stale, so the row's snapshot is read before stamping and saving.
     */
    public function testRescueTakesTheRowsSnapshotBeforeStampingAndSaving(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);
        $reloaded = $this->buildReloadedQuote([]);
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);

        $sequence = [];
        $this->captureSnapshotMock->expects($this->once())->method('adoptPersistedSnapshot')->with($reloaded)
            ->willReturnCallback(function () use (&$sequence) {
                $sequence[] = 'adopt';
            });
        $this->captureSnapshotMock->method('copyPaidRecollectAndStamp')->willReturnCallback(function () use (&$sequence) {
            $sequence[] = 'stamp';
        });
        $this->cartRepositoryMock->method('save')->willReturnCallback(function () use (&$sequence) {
            $sequence[] = 'save';
        });
        $this->cartManagementMock->method('placeOrder')->willReturnCallback(function () use (&$sequence) {
            $sequence[] = 'placeOrder';
            return 77;
        });
        $this->orderRepositoryMock->method('get')->willReturn($this->buildOrder(77, 'W000000077'));

        $this->invoke($quote, 'processing', 'pay-webhook-999');

        $this->assertSame(['adopt', 'stamp', 'save', 'placeOrder'], $sequence);
    }

    /**
     * 'failed' never maps to STATE_PROCESSING, so the method returns before markers or placeOrder.
     */
    public function testNonCaptureStatusRecordsNoFreezeMarker(): void
    {
        $quote = $this->buildInitialQuote(42);
        $this->lockManagerMock->method('lock')->willReturn(true);

        $reloaded = $this->buildReloadedQuote([]);
        $written = [];
        $reloaded->method('setData')->willReturnCallback(
            function ($key, $value = null) use (&$written, $reloaded) {
                $written[$key] = $value;
                return $reloaded;
            }
        );
        $this->cartRepositoryMock->method('get')->willReturn($reloaded);
        $this->controller->method('findOrder')->willReturn(null);
        $this->cartManagementMock->expects($this->never())->method('placeOrder');

        $this->assertNull($this->invoke($quote, 'failed', 'pay-webhook-999'));
        $this->assertArrayNotHasKey('paystand_capture_status', $written);
    }

    /**
     * The quote passed in. Only its id is read before the method reloads the quote.
     *
     * @return Quote|MockObject
     */
    private function buildInitialQuote(int $id)
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $quote->method('getId')->willReturn($id);
        return $quote;
    }

    /**
     * The quote cartRepository->get() returns inside the lock. The defaults are a quote the
     * rescue can place: active, one item, payment method, email, and a recorded payment.
     *
     * @param array $overrides active|items|customerEmail|billingEmail|shippingEmail|paymentMethod|paystandPaymentId
     * @return Quote|MockObject
     */
    private function buildReloadedQuote(array $overrides)
    {
        $config = array_merge([
            'active'            => true,
            'items'             => 1,
            'customerEmail'     => 'shopper@example.com',
            'billingEmail'      => null,
            'shippingEmail'     => null,
            'paymentMethod'         => Directpost::METHOD_CODE,
            'paystandPaymentId'     => 'pay-default123',
            'paystandCaptureStatus' => null,
            // The quote row's status now; null leaves getResource() unset, so the
            // re-read fails as it does in tests that do not model the row.
            'persistedCaptureStatus' => null,
        ], $overrides);

        // getCustomerEmail/setCustomerEmail are magic data accessors on Quote.
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getId', 'getIsActive', 'setIsActive', 'getItemsCount',
                'getPayment', 'getBillingAddress', 'getShippingAddress', 'collectTotals',
                'getData', 'setData', 'getResource',
            ])
            ->addMethods(['getCustomerEmail', 'setCustomerEmail'])
            ->getMock();

        $quote->method('getId')->willReturn(42);
        $quote->method('getIsActive')->willReturn($config['active']);
        $quote->method('getItemsCount')->willReturn($config['items']);
        $quote->method('getCustomerEmail')->willReturn($config['customerEmail']);
        $quote->method('collectTotals')->willReturnSelf();
        // Keyed callback, not ->with(): the rescue reads the capture status too, and a
        // single-argument constraint would turn that read into a masked failure.
        $quote->method('getData')->willReturnCallback(
            function ($key = '', $index = null) use ($config) {
                if ($key === 'paystand_payment_id') {
                    return $config['paystandPaymentId'];
                }
                if ($key === 'paystand_capture_status') {
                    return $config['paystandCaptureStatus'];
                }
                return null;
            }
        );

        if ($config['persistedCaptureStatus'] !== null) {
            $quote->method('getResource')->willReturn($this->quoteRowWithStatus($config['persistedCaptureStatus']));
        }

        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getMethod', 'setMethod'])
            ->getMock();
        $payment->method('getMethod')->willReturn($config['paymentMethod']);
        $quote->method('getPayment')->willReturn($payment);

        $quote->method('getBillingAddress')->willReturn($this->buildAddress($config['billingEmail']));
        $quote->method('getShippingAddress')->willReturn($this->buildAddress($config['shippingEmail']));

        return $quote;
    }

    /**
     * The quote resource as the status re-read uses it: one row, one column.
     *
     * @return object
     */
    /**
     * @param array<string, mixed> $row
     * @param callable|null $onUpdate null = update must not run
     * @return \PHPUnit\Framework\MockObject\MockObject
     */
    private function quoteConnection(array $row, $onUpdate)
    {
        $select = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['from', 'where'])
            ->getMock();
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['select', 'fetchRow', 'update'])
            ->getMock();
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturn($row);
        if ($onUpdate === null) {
            $connection->expects($this->never())->method('update');
        } else {
            $connection->expects($this->once())->method('update')->willReturnCallback($onUpdate);
        }
        return $connection;
    }

    /**
     * @param \PHPUnit\Framework\MockObject\MockObject $connection
     * @return \PHPUnit\Framework\MockObject\MockObject
     */
    private function quoteResource($connection)
    {
        $resource = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getConnection', 'getMainTable'])
            ->getMock();
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('quote');
        return $resource;
    }

    private function quoteRowWithStatus(string $status)
    {
        $select = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['from', 'where'])
            ->getMock();
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['select', 'fetchOne'])
            ->getMock();
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturn($status);
        $resource = $this->getMockBuilder(\stdClass::class)
            ->addMethods(['getConnection', 'getMainTable'])
            ->getMock();
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('quote');
        return $resource;
    }

    /**
     * @param string|null $email
     * @return Address|MockObject
     */
    private function buildAddress($email)
    {
        $address = $this->getMockBuilder(Address::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEmail'])
            ->getMock();
        $address->method('getEmail')->willReturn($email);
        return $address;
    }

    /** @return Order|MockObject */
    private function buildOrder(int $id, string $incrementId)
    {
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->getMock();
        $order->method('getId')->willReturn($id);
        $order->method('getIncrementId')->willReturn($incrementId);
        return $order;
    }

    private function buildDatedOrder(int $id, string $incrementId, string $createdAt)
    {
        $order = $this->buildOrder($id, $incrementId);
        $order->method('getCreatedAt')->willReturn($createdAt);
        return $order;
    }

    /**
     * Sets a property on the controller, including inherited private ones.
     *
     * @param mixed $value
     */
    private function set(string $name, $value): void
    {
        $class = new \ReflectionClass($this->controller);
        while ($class) {
            try {
                $prop = $class->getProperty($name);
                $prop->setAccessible(true);
                $prop->setValue($this->controller, $value);
                return;
            } catch (\ReflectionException $e) {
                $class = $class->getParentClass() ?: null;
            }
        }
        throw new \RuntimeException("Property '{$name}' not found on " . get_class($this->controller));
    }

    /**
     * @param string $name
     * @return mixed
     */
    private function read(string $name)
    {
        $prop = new \ReflectionProperty(Paystand::class, $name);
        $prop->setAccessible(true);
        return $prop->getValue($this->controller);
    }

    /**
     * Run the real fetchPaystandPaymentStatus() against a mocked HTTP client.
     *
     * @param Curl|MockObject|null $curl null = the client must not be created
     * @param string $paymentId
     * @param bool $sandbox
     * @param string|null $token
     * @return string|null
     */
    private function readStatus($curl, string $paymentId, bool $sandbox = false, ?string $token = 'tok-1', $logger = null): ?string
    {
        $this->controller = $this->getMockBuilder(Paystand::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOrder'])
            ->getMock();

        $curlFactory = $this->getMockBuilder(CurlFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        if ($curl) {
            $curlFactory->method('create')->willReturn($curl);
        } else {
            $curlFactory->expects($this->never())->method('create');
        }
        $scopeConfig = $this->getMockBuilder(ScopeConfigInterface::class)->getMockForAbstractClass();
        $scopeConfig->method('getValue')->willReturnCallback(
            function ($path) use ($sandbox) {
                if ($path === PaystandPaymentReader::CUSTOMER_ID) {
                    return 'cust-1';
                }
                if ($path === PaystandPaymentReader::USE_SANDBOX) {
                    return $sandbox ? '1' : '0';
                }
                return null;
            }
        );
        $this->set('paymentReader', new PaystandPaymentReader(
            $scopeConfig,
            $curlFactory,
            $this->getMockBuilder(\Psr\Log\LoggerInterface::class)->getMockForAbstractClass()
        ));
        $this->set('paystandAccessToken', $token);
        $this->set(
            '_logger',
            $logger ?: $this->getMockBuilder(\Psr\Log\LoggerInterface::class)->getMockForAbstractClass()
        );

        $method = new \ReflectionMethod(Paystand::class, 'fetchPaystandPaymentStatus');
        $method->setAccessible(true);
        return $method->invoke($this->controller, $paymentId);
    }

    /**
     * @param int $httpStatus
     * @param string $body
     * @return Curl|MockObject
     */
    private function statusCurl(int $httpStatus, string $body)
    {
        $curl = $this->getMockBuilder(Curl::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setHeaders', 'setTimeout', 'get', 'getStatus', 'getBody'])
            ->getMock();
        $curl->method('getStatus')->willReturn($httpStatus);
        $curl->method('getBody')->willReturn($body);
        return $curl;
    }
}

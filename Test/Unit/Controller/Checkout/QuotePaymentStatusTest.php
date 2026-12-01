<?php

namespace PayStand\PayStandMagento\Test\Unit\Controller\Checkout;

use PayStand\PayStandMagento\Controller\Checkout\QuotePaymentStatus;
use PayStand\PayStandMagento\Helper\QuoteAccess;
use PayStand\PayStandMagento\Helper\PreauthStore;
use PayStand\PayStandMagento\Model\PreauthTotals;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\Session\SessionManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/**
 * Tests for QuotePaymentStatus::execute(), the duplicate-payment check before the widget
 * opens. QuoteAccess is mocked; QuoteAccessTest covers it.
 */
class QuotePaymentStatusTest extends TestCase
{
    /** @var QuotePaymentStatus|MockObject */
    private $controller;

    /** @var HttpRequest|MockObject */
    private $requestMock;

    /** @var JsonResult|MockObject */
    private $jsonResultMock;

    /** @var QuoteAccess|MockObject */
    private $quoteAccessMock;

    /** @var SessionManagerInterface|MockObject */
    private $sessionManagerMock;

    /** @var LoggerInterface|MockObject */
    private $loggerMock;

    /** @var array|null */
    private $captured;

    /** @var string[] Order in which the session read, close and order lookup ran. */
    private $sequence;

    protected function setUp(): void
    {
        $this->captured = null;
        $this->sequence = [];

        $this->requestMock = $this->getMockBuilder(HttpRequest::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->jsonResultMock = $this->getMockBuilder(JsonResult::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->jsonResultMock->method('setHttpResponseCode')->willReturnSelf();
        $this->jsonResultMock->method('setData')->willReturnCallback(function ($data) {
            $this->captured = $data;
            return $this->jsonResultMock;
        });

        $jsonResultFactoryMock = $this->getMockBuilder(JsonFactory::class)
            ->disableOriginalConstructor()
            ->getMock();
        $jsonResultFactoryMock->method('create')->willReturn($this->jsonResultMock);

        $this->quoteAccessMock = $this->getMockBuilder(QuoteAccess::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->loggerMock = $this->getMockBuilder(LoggerInterface::class)->getMockForAbstractClass();

        $this->sessionManagerMock = $this->getMockBuilder(SessionManagerInterface::class)
            ->getMockForAbstractClass();
        $this->sessionManagerMock->method('writeClose')->willReturnCallback(function () {
            $this->sequence[] = 'writeClose';
        });

        $this->controller = $this->getMockBuilder(QuotePaymentStatus::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();

        $this->set('logger',            $this->loggerMock);
        $this->set('resultJsonFactory', $jsonResultFactoryMock);
        $this->set('quoteAccess',       $this->quoteAccessMock);
        $this->set('sessionManager',    $this->sessionManagerMock);
        $this->set('preauthStore',      new PreauthStore($this->createMock(ResourceConnection::class), new PreauthTotals()));
        $this->set('_request',          $this->requestMock);
    }

    public function testFailsOpenWhenQuoteIdMissing(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn(null);

        $this->controller->execute();

        $this->assertTrue($this->captured['success']);
        $this->assertFalse($this->captured['alreadyPaid']);
    }

    /**
     * An unknown quote gets the generic "not paid" response. It leaks nothing and blocks no first payment.
     */
    public function testFailsClosedWhenQuoteNotAuthorized(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');
        $this->quoteAccessMock->method('getAuthorizedQuote')->willReturn(null);
        $this->quoteAccessMock->expects($this->never())->method('findOrderByQuoteId');

        $this->controller->execute();

        $this->assertTrue($this->captured['success']);
        $this->assertFalse($this->captured['alreadyPaid']);
        $this->assertNull($this->captured['paymentId']);
        $this->assertFalse($this->captured['orderExists']);
        $this->assertNull($this->captured['incrementId']);
    }

    public function testAlreadyPaidWhenQuoteHasRecordedPaymentId(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');

        $quoteMock = $this->buildQuoteMock(4189563, 'lrawr60sjqaklyui6a84tcvh');
        $this->quoteAccessMock->method('getAuthorizedQuote')->willReturn($quoteMock);

        // No order yet for this quote — the paid-but-orderless case.
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturn(null);

        $this->controller->execute();

        $this->assertTrue($this->captured['alreadyPaid']);
        $this->assertSame('lrawr60sjqaklyui6a84tcvh', $this->captured['paymentId']);
        $this->assertFalse($this->captured['orderExists']);
    }

    public function testAlreadyPaidWhenOrderExistsEvenWithoutRecordedPaymentId(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');

        $quoteMock = $this->buildQuoteMock(4189563, null);
        $this->quoteAccessMock->method('getAuthorizedQuote')->willReturn($quoteMock);

        $orderMock = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->getMock();
        $orderMock->method('getId')->willReturn(7);
        $orderMock->method('getIncrementId')->willReturn('W001369548');
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturn($orderMock);

        $this->controller->execute();

        $this->assertTrue($this->captured['alreadyPaid']);
        $this->assertTrue($this->captured['orderExists']);
        $this->assertSame('W001369548', $this->captured['incrementId']);
    }

    public function testHoldOnlyQuoteIsAuthorizedAndNotPaid(): void
    {
        $this->requestHeldQuote('10.00');

        $this->controller->execute();

        $this->assertFalse($this->captured['alreadyPaid']);
        $this->assertTrue($this->captured['alreadyAuthorized']);
    }

    /**
     * The cart changed after the hold, so the payer may pay again for the new total.
     */
    public function testHoldForAnotherCartTotalIsNotAuthorized(): void
    {
        $this->requestHeldQuote('8.00');

        $this->controller->execute();

        $this->assertFalse($this->captured['alreadyAuthorized']);
    }

    public function testNotPaidWhenNoPaymentAndNoOrder(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');

        $quoteMock = $this->buildQuoteMock(4189563, null);
        $this->quoteAccessMock->method('getAuthorizedQuote')->willReturn($quoteMock);
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturn(null);

        $this->controller->execute();

        $this->assertTrue($this->captured['success']);
        $this->assertFalse($this->captured['alreadyPaid']);
        $this->assertNull($this->captured['paymentId']);
        $this->assertFalse($this->captured['orderExists']);
    }

    public function testMaskedGuestQuoteIdIsPassedToQuoteAccess(): void
    {
        $maskedId = 'abc123maskedguestid456';
        $this->requestMock->method('getParam')->with('quote')->willReturn($maskedId);

        $quoteMock = $this->buildQuoteMock(777, 'lrawr60sjqaklyui6a84tcvh');
        $this->quoteAccessMock->expects($this->once())
            ->method('getAuthorizedQuote')
            ->with($maskedId)
            ->willReturn($quoteMock);
        $this->quoteAccessMock->method('findOrderByQuoteId')->with(777)->willReturn(null);

        $this->controller->execute();

        $this->assertTrue($this->captured['alreadyPaid']);
        $this->assertSame('lrawr60sjqaklyui6a84tcvh', $this->captured['paymentId']);
    }

    // ── Session release ──────────────────────────────────────────────────────

    /**
     * The check runs while a payment is taken, so it must not hold the session open.
     */
    public function testClosesTheSessionOnTheAuthorizedPath(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');
        $this->quoteAccessMock->method('getAuthorizedQuote')
            ->willReturn($this->buildQuoteMock(4189563, null));
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturn(null);

        $this->controller->execute();

        $this->assertSame(1, $this->countWriteCloses());
    }

    public function testClosesTheSessionWhenQuoteIdIsMissing(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn(null);

        $this->controller->execute();

        $this->assertSame(1, $this->countWriteCloses());
        $this->assertFalse($this->captured['alreadyPaid']);
    }

    /**
     * The order lookup is the slow part of the request.
     */
    public function testClosesTheSessionAfterAuthorizingAndBeforeTheOrderLookup(): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');

        $quoteMock = $this->buildQuoteMock(4189563, null);
        $this->quoteAccessMock->method('getAuthorizedQuote')->willReturnCallback(function () use ($quoteMock) {
            $this->sequence[] = 'authorize';
            return $quoteMock;
        });
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturnCallback(function () {
            $this->sequence[] = 'findOrder';
            return null;
        });

        $this->controller->execute();

        $this->assertSame(['authorize', 'writeClose', 'findOrder'], $this->sequence);
    }

    public function testAFailedSessionCloseIsLoggedAndStillAnswers(): void
    {
        $this->sessionManagerMock = $this->getMockBuilder(SessionManagerInterface::class)
            ->getMockForAbstractClass();
        $this->sessionManagerMock->method('writeClose')
            ->willThrowException(new \RuntimeException('redis gone'));
        $this->set('sessionManager', $this->sessionManagerMock);

        $this->loggerMock->expects($this->once())
            ->method('error')
            ->with($this->stringContains('Could not close session'));

        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');
        $this->quoteAccessMock->method('getAuthorizedQuote')
            ->willReturn($this->buildQuoteMock(4189563, null));
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturn(null);

        $this->controller->execute();

        $this->assertTrue($this->captured['success']);
        $this->assertFalse($this->captured['alreadyPaid']);
    }

    private function countWriteCloses(): int
    {
        return count(array_filter($this->sequence, function ($event) {
            return $event === 'writeClose';
        }));
    }

    /**
     * @param string|null $paymentId
     * @return Quote|MockObject
     */
    private function requestHeldQuote(string $heldCartTotal): void
    {
        $this->requestMock->method('getParam')->with('quote')->willReturn('4189563');

        $data = [
            'paystand_preauth_id' => 'preauth-1',
            'paystand_preauth_currency' => 'USD',
            'paystand_preauth_cart_total' => $heldCartTotal,
            'base_currency_code' => 'USD',
            'base_grand_total' => '10.00'
        ];
        $quoteMock = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getData'])
            ->getMock();
        $quoteMock->method('getId')->willReturn(4189563);
        $quoteMock->method('getData')->willReturnCallback(function ($key) use ($data) {
            return $data[$key] ?? null;
        });
        $this->quoteAccessMock->method('getAuthorizedQuote')->willReturn($quoteMock);
        $this->quoteAccessMock->method('findOrderByQuoteId')->willReturn(null);
    }

    private function buildQuoteMock(int $id, $paymentId)
    {
        $quoteMock = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getData'])
            ->getMock();
        $quoteMock->method('getId')->willReturn($id);
        $quoteMock->method('getData')->willReturnCallback(function ($key) use ($paymentId) {
            if ($key === 'paystand_payment_id') {
                return $paymentId;
            }
            return null;
        });
        return $quoteMock;
    }

    /** @param mixed $value */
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
}

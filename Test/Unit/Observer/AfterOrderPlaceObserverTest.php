<?php

namespace PayStand\PayStandMagento\Test\Unit\Observer;

use PayStand\PayStandMagento\Helper\QuoteAccess;
use PayStand\PayStandMagento\Model\PaymentAmountGate;
use PayStand\PayStandMagento\Model\PaystandPaymentReader;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Quote\Model\Quote;
use PayStand\PayStandMagento\Model\Directpost;
use PayStand\PayStandMagento\Model\PaymentRead;
use PayStand\PayStandMagento\Observer\AfterOrderPlaceObserver;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Magento\Sales\Model\Service\InvoiceService;
use Magento\Framework\DB\TransactionFactory;
use Magento\Sales\Api\InvoiceRepositoryInterface;
use Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory;
use Magento\Quote\Model\QuoteFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

class AfterOrderPlaceObserverTest extends TestCase
{
    /** @var AfterOrderPlaceObserver */
    protected $observer;

    /** @var LoggerInterface|MockObject */
    protected $loggerMock;

    /** @var ScopeConfigInterface|MockObject */
    protected $scopeConfigMock;

    /** @var CartRepositoryInterface|MockObject */
    protected $cartRepositoryMock;

    /** @var OrderRepositoryInterface|MockObject */
    protected $orderRepositoryMock;

    /** @var PaystandPaymentReader|MockObject */
    protected $paymentReaderMock;

    /** @var QuoteIdMaskFactory|MockObject */
    protected $quoteIdMaskFactoryMock;

    /** @var QuoteAccess|MockObject */
    protected $quoteAccessMock;

    protected function setUp(): void
    {
        $this->loggerMock = $this->getMockBuilder(LoggerInterface::class)
            ->getMockForAbstractClass();

        $this->scopeConfigMock = $this->getMockBuilder(ScopeConfigInterface::class)
            ->getMockForAbstractClass();

        $this->cartRepositoryMock = $this->getMockBuilder(CartRepositoryInterface::class)
            ->getMockForAbstractClass();

        $this->orderRepositoryMock = $this->getMockBuilder(OrderRepositoryInterface::class)
            ->getMockForAbstractClass();

        $this->paymentReaderMock = $this->getMockBuilder(PaystandPaymentReader::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->paymentReaderMock->method('accessToken')->willReturn('tok-1');

        $this->quoteIdMaskFactoryMock = $this->getMockBuilder(QuoteIdMaskFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();

        $this->quoteAccessMock = $this->getMockBuilder(QuoteAccess::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->quoteAccessMock->method('findOrderByPaystandPaymentId')->willReturn(null);
        $this->quoteAccessMock->method('newestOrderForQuoteId')->willReturn(null);

        $this->observer = $this->buildObserver($this->quoteAccessMock);
    }

    private function buildObserver(QuoteAccess $quoteAccess): AfterOrderPlaceObserver
    {
        return new AfterOrderPlaceObserver(
            $this->loggerMock,
            $this->scopeConfigMock,
            $this->getMockBuilder(BuilderInterface::class)->getMockForAbstractClass(),
            $this->getMockBuilder(InvoiceService::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(TransactionFactory::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(InvoiceRepositoryInterface::class)->getMockForAbstractClass(),
            $this->getMockBuilder(CollectionFactory::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(QuoteFactory::class)->disableOriginalConstructor()->getMock(),
            $this->cartRepositoryMock,
            $this->orderRepositoryMock,
            new PaymentAmountGate($this->loggerMock),
            $this->paymentReaderMock,
            $this->quoteIdMaskFactoryMock,
            $quoteAccess
        );
    }

    public function testExecuteRunsWithoutExceptionForNonPaystandOrder(): void
    {
        $paymentMock = $this->getMockBuilder(Order\Payment::class)
            ->disableOriginalConstructor()
            ->getMock();
        $paymentMock->method('getMethod')->willReturn('other_method');

        $orderMock = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->getMock();
        $orderMock->method('getQuoteId')->willReturn(null);
        $orderMock->method('getPayment')->willReturn($paymentMock);

        $eventMock = $this->getMockBuilder(Event::class)
            ->disableOriginalConstructor()
            ->addMethods(['getOrder'])
            ->getMock();
        $eventMock->method('getOrder')->willReturn($orderMock);

        $observerMock = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observerMock->method('getEvent')->willReturn($eventMock);

        $this->loggerMock->expects($this->atLeastOnce())->method('debug');

        $this->observer->execute($observerMock);
    }

    public function testRecordedPaymentConfirmedByPaystandMovesTheOrderToProcessing(): void
    {
        $this->paymentReaderMock->method('read')->with('pay-1', 'tok-1')
            ->willReturn(PaymentRead::found(self::payment('42')));

        $this->assertContains(Order::STATE_PROCESSING, $this->placeOrderStates());
    }

    public function testRecordedPaymentForAGuestCartMatchesTheMaskedQuoteId(): void
    {
        $this->maskQuoteAs('masked-42');
        $this->paymentReaderMock->method('read')
            ->willReturn(PaymentRead::found(self::payment('masked-42')));

        $this->assertContains(Order::STATE_PROCESSING, $this->placeOrderStates());
    }

    public function testRecordedPaymentForAnotherCartLeavesTheOrderPending(): void
    {
        $this->maskQuoteAs('masked-42');
        $this->paymentReaderMock->method('read')
            ->willReturn(PaymentRead::found(self::payment('99')));

        $this->assertNotContains(Order::STATE_PROCESSING, $this->placeOrderStates());
    }

    public function testPaymentAlreadySettledOnAForeignOrderLeavesTheOrderPending(): void
    {
        $foreign = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->getMock();
        $foreign->method('getId')->willReturn(7);
        $foreign->method('getIncrementId')->willReturn('W001402385');

        $this->quoteAccessMock = $this->getMockBuilder(QuoteAccess::class)
            ->disableOriginalConstructor()
            ->getMock();
        $this->quoteAccessMock->method('findOrderByPaystandPaymentId')->with('pay-1')->willReturn($foreign);
        $this->quoteAccessMock->method('orderBelongsToQuote')->with($foreign, $this->anything())->willReturn(false);
        $this->quoteAccessMock->expects($this->once())
            ->method('reportForeignOrder')
            ->with($this->anything(), $foreign, 'order place confirm');
        $this->observer = $this->buildObserver($this->quoteAccessMock);

        $this->paymentReaderMock->method('read')->with('pay-1', 'tok-1')
            ->willReturn(PaymentRead::found(self::payment('42')));

        $this->assertNotContains(Order::STATE_PROCESSING, $this->placeOrderStates());
    }

    public function testUnreadablePaymentLeavesTheOrderPending(): void
    {
        $this->paymentReaderMock->method('read')->willReturn(PaymentRead::failed('http_500'));

        $this->assertNotContains(Order::STATE_PROCESSING, $this->placeOrderStates());
    }

    public function testPaymentNotYetPaidLeavesTheOrderPending(): void
    {
        $this->paymentReaderMock->method('read')
            ->willReturn(PaymentRead::found(['status' => 'processing'] + self::payment('42')));

        $this->assertNotContains(Order::STATE_PROCESSING, $this->placeOrderStates());
    }

    /**
     * Places a Paystand order for quote 42, which checkout stamped with payment pay-1,
     * and returns every state the observer set on the order.
     *
     * @return string[]
     */
    private function placeOrderStates(): array
    {
        $this->scopeConfigMock->method('getValue')->willReturnMap([
            [AfterOrderPlaceObserver::UPDATE_ORDER_ON, AfterOrderPlaceObserver::STORE_SCOPE, null, 'posted'],
        ]);

        $quotePayment = $this->getMockBuilder(\Magento\Quote\Model\Quote\Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation'])
            ->getMock();
        $quotePayment->method('getAdditionalInformation')->willReturn(null);
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getPayment', 'getData'])
            ->getMock();
        $quote->method('getId')->willReturn(42);
        $quote->method('getPayment')->willReturn($quotePayment);
        $quote->method('getData')->willReturnMap([['paystand_payment_id', null, 'pay-1']]);
        $this->cartRepositoryMock->method('get')->willReturn($quote);

        $orderPayment = $this->getMockBuilder(Order\Payment::class)
            ->disableOriginalConstructor()
            ->getMock();
        $orderPayment->method('getMethod')->willReturn(Directpost::METHOD_CODE);

        $states = [];
        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->getMock();
        // Null id keeps createTransaction from running in these unit tests.
        $order->method('getId')->willReturn(null);
        $order->method('getQuoteId')->willReturn(42);
        $order->method('getPayment')->willReturn($orderPayment);
        $this->orderRepositoryMock->method('get')->willReturn($order);
        $order->method('setState')->willReturnCallback(
            function ($state) use (&$states, $order) {
                $states[] = $state;
                return $order;
            }
        );

        $event = $this->getMockBuilder(Event::class)
            ->disableOriginalConstructor()
            ->addMethods(['getOrder'])
            ->getMock();
        $event->method('getOrder')->willReturn($order);
        $observer = $this->getMockBuilder(Observer::class)
            ->disableOriginalConstructor()
            ->getMock();
        $observer->method('getEvent')->willReturn($event);

        $this->observer->execute($observer);
        return $states;
    }

    private function maskQuoteAs(string $maskedId): void
    {
        $mask = $this->getMockBuilder(QuoteIdMask::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->addMethods(['getMaskedId'])
            ->getMock();
        $mask->method('load')->with('42', 'quote_id')->willReturnSelf();
        $mask->method('getMaskedId')->willReturn($maskedId);
        $this->quoteIdMaskFactoryMock->method('create')->willReturn($mask);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payment(string $paidQuote): array
    {
        return [
            'id'       => 'pay-1',
            'status'   => 'posted',
            'amount'   => '10.00',
            'currency' => 'USD',
            'meta'     => ['source' => 'magento 2', 'quote' => $paidQuote],
        ];
    }
}

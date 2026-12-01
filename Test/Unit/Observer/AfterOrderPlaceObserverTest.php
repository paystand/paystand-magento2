<?php

namespace PayStand\PayStandMagento\Test\Unit\Observer;

use PayStand\PayStandMagento\Helper\PreauthStore;
use PayStand\PayStandMagento\Model\Directpost;
use PayStand\PayStandMagento\Model\PaymentAmountGate;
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
    private const QUOTE_ID = 7;

    /** @var Order|MockObject the order the last placedPaystandOrder() built */
    private $order;

    /** @var AfterOrderPlaceObserver */
    protected $observer;

    /** @var LoggerInterface|MockObject */
    protected $loggerMock;

    /** @var ScopeConfigInterface|MockObject */
    protected $scopeConfigMock;

    /** @var CartRepositoryInterface|MockObject */
    protected $cartRepositoryMock;

    protected function setUp(): void
    {
        $this->loggerMock = $this->getMockBuilder(LoggerInterface::class)
            ->getMockForAbstractClass();

        $this->scopeConfigMock = $this->getMockBuilder(ScopeConfigInterface::class)
            ->getMockForAbstractClass();

        $this->cartRepositoryMock = $this->getMockBuilder(CartRepositoryInterface::class)
            ->getMockForAbstractClass();

        $this->observer = new AfterOrderPlaceObserver(
            $this->loggerMock,
            $this->scopeConfigMock,
            $this->getMockBuilder(BuilderInterface::class)->getMockForAbstractClass(),
            $this->getMockBuilder(InvoiceService::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(TransactionFactory::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(InvoiceRepositoryInterface::class)->getMockForAbstractClass(),
            $this->getMockBuilder(CollectionFactory::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(QuoteFactory::class)->disableOriginalConstructor()->getMock(),
            $this->cartRepositoryMock,
            $this->getMockBuilder(OrderRepositoryInterface::class)->getMockForAbstractClass(),
            new PaymentAmountGate($this->loggerMock),
            $this->createMock(PreauthStore::class)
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

    public function testHoldOnlyQuoteCopiesTheHoldOntoTheOrder(): void
    {
        $store = $this->holdOnlyStore();
        $store->expects($this->once())->method('copyQuoteToOrder');

        $this->observerFor($store, $this->invoiceService())->execute($this->placedPaystandOrder());
    }

    public function testHoldOnlyQuoteIsNotInvoiced(): void
    {
        $invoiceService = $this->invoiceService();
        $invoiceService->expects($this->never())->method('prepareInvoice');

        $this->observerFor($this->holdOnlyStore(), $invoiceService)->execute($this->placedPaystandOrder());
    }

    /** @return PreauthStore|MockObject */
    private function holdOnlyStore()
    {
        $store = $this->createMock(PreauthStore::class);
        $store->method('isHoldOnly')->willReturn(true);

        return $store;
    }

    /** @return InvoiceService|MockObject */
    private function invoiceService()
    {
        return $this->getMockBuilder(InvoiceService::class)->disableOriginalConstructor()->getMock();
    }

    private function observerFor(PreauthStore $store, InvoiceService $invoiceService): AfterOrderPlaceObserver
    {
        $quote = $this->getMockBuilder(\Magento\Quote\Model\Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->getMock();
        $quote->method('getId')->willReturn(self::QUOTE_ID);
        $this->cartRepositoryMock->method('get')->willReturn($quote);

        $orders = $this->getMockBuilder(OrderRepositoryInterface::class)->getMockForAbstractClass();
        $orders->method('get')->willReturnCallback(function () {
            return $this->order;
        });

        return new AfterOrderPlaceObserver(
            $this->loggerMock,
            $this->scopeConfigMock,
            $this->getMockBuilder(BuilderInterface::class)->getMockForAbstractClass(),
            $invoiceService,
            $this->getMockBuilder(TransactionFactory::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(InvoiceRepositoryInterface::class)->getMockForAbstractClass(),
            $this->getMockBuilder(CollectionFactory::class)->disableOriginalConstructor()->getMock(),
            $this->getMockBuilder(QuoteFactory::class)->disableOriginalConstructor()->getMock(),
            $this->cartRepositoryMock,
            $orders,
            new PaymentAmountGate($this->loggerMock),
            $store
        );
    }

    private function placedPaystandOrder(): Observer
    {
        $payment = $this->getMockBuilder(Order\Payment::class)->disableOriginalConstructor()->getMock();
        $payment->method('getMethod')->willReturn(Directpost::METHOD_CODE);

        $this->order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getQuoteId', 'getPayment', 'getState', 'getStatus'])
            ->getMock();
        $this->order->method('getId')->willReturn(9);
        $this->order->method('getQuoteId')->willReturn(self::QUOTE_ID);
        $this->order->method('getPayment')->willReturn($payment);
        $this->order->method('getState')->willReturn('pending');
        $this->order->method('getStatus')->willReturn('pending');

        $event = $this->getMockBuilder(Event::class)
            ->disableOriginalConstructor()
            ->addMethods(['getOrder'])
            ->getMock();
        $event->method('getOrder')->willReturn($this->order);

        $observer = $this->getMockBuilder(Observer::class)->disableOriginalConstructor()->getMock();
        $observer->method('getEvent')->willReturn($event);

        return $observer;
    }
}

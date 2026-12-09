<?php

namespace PayStand\PayStandMagento\Test\Unit\Helper;

use PayStand\PayStandMagento\Helper\QuoteAccess;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdMask;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Collection as OrderCollection;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;

/**
 * Tests for Helper\QuoteAccess, the quote lookup and session check for the checkout AJAX
 * endpoints. A masked id is allowed. A numeric id needs the owning customer or the
 * session's own quote; otherwise access is denied.
 */
class QuoteAccessTest extends TestCase
{
    /** @var QuoteAccess */
    private $helper;

    /** @var QuoteIdMaskFactory|MockObject */
    private $quoteIdMaskFactoryMock;

    /** @var CartRepositoryInterface|MockObject */
    private $cartRepositoryMock;

    /** @var CustomerSession|MockObject */
    private $customerSessionMock;

    /** @var CheckoutSession|MockObject */
    private $checkoutSessionMock;

    /** @var OrderCollectionFactory|MockObject */
    private $orderCollectionFactoryMock;

    protected function setUp(): void
    {
        $this->quoteIdMaskFactoryMock = $this->getMockBuilder(QuoteIdMaskFactory::class)
            ->disableOriginalConstructor()
            ->getMock();

        $this->cartRepositoryMock = $this->getMockBuilder(CartRepositoryInterface::class)
            ->getMockForAbstractClass();

        $this->customerSessionMock = $this->getMockBuilder(CustomerSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['isLoggedIn', 'getCustomerId'])
            ->getMock();

        $this->checkoutSessionMock = $this->getMockBuilder(CheckoutSession::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQuoteId'])
            ->getMock();

        $this->orderCollectionFactoryMock = $this->getMockBuilder(OrderCollectionFactory::class)
            ->disableOriginalConstructor()
            ->getMock();

        $loggerMock = $this->getMockBuilder(LoggerInterface::class)->getMockForAbstractClass();

        $this->helper = new QuoteAccess(
            $this->quoteIdMaskFactoryMock,
            $this->cartRepositoryMock,
            $this->customerSessionMock,
            $this->checkoutSessionMock,
            $this->orderCollectionFactoryMock,
            $loggerMock
        );
    }

    public function testNumericIdIsReturnedAsIs(): void
    {
        $this->assertSame(4189563, $this->helper->resolveRealQuoteId('4189563'));
        $this->assertSame(47, $this->helper->resolveRealQuoteId(47));
    }

    public function testMaskedIdIsResolvedThroughQuoteIdMask(): void
    {
        $this->setupMask(4189563);

        $this->assertSame(4189563, $this->helper->resolveRealQuoteId('maskedguesttoken123'));
    }

    public function testUnresolvableMaskedIdThrows(): void
    {
        $this->setupMask(null);

        $this->expectException(NoSuchEntityException::class);
        $this->helper->resolveRealQuoteId('bogusmaskedtoken');
    }

    public function testMaskedIdGrantsAccess(): void
    {
        $quote = $this->buildQuoteMock(4189563, 999);

        $this->assertTrue($this->helper->canAccess($quote, true));
    }

    public function testNumericIdWithOwningCustomerSessionGrantsAccess(): void
    {
        $quote = $this->buildQuoteMock(4189563, 555);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(true);
        $this->customerSessionMock->method('getCustomerId')->willReturn(555);

        $this->assertTrue($this->helper->canAccess($quote, false));
    }

    public function testNumericIdWithMatchingCheckoutSessionQuoteGrantsAccess(): void
    {
        // Guest-created quote (no customer) but it IS the session's own cart.
        $quote = $this->buildQuoteMock(4189563, null);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(false);
        $this->checkoutSessionMock->method('getQuoteId')->willReturn(4189563);

        $this->assertTrue($this->helper->canAccess($quote, false));
    }

    public function testNumericIdWithForeignSessionIsDenied(): void
    {
        // Attacker probing a sequential id: logged out, different session quote.
        $quote = $this->buildQuoteMock(4189563, 555);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(false);
        $this->checkoutSessionMock->method('getQuoteId')->willReturn(999999);

        $this->assertFalse($this->helper->canAccess($quote, false));
    }

    public function testNumericIdWithDifferentLoggedInCustomerIsDenied(): void
    {
        $quote = $this->buildQuoteMock(4189563, 555);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(true);
        $this->customerSessionMock->method('getCustomerId')->willReturn(666);
        $this->checkoutSessionMock->method('getQuoteId')->willReturn(999999);

        $this->assertFalse($this->helper->canAccess($quote, false));
    }

    public function testGetAuthorizedQuoteReturnsNullForForeignNumericId(): void
    {
        $quote = $this->buildQuoteMock(4189563, 555);
        $this->cartRepositoryMock->method('get')->with(4189563)->willReturn($quote);
        $this->customerSessionMock->method('isLoggedIn')->willReturn(false);
        $this->checkoutSessionMock->method('getQuoteId')->willReturn(1);

        $this->assertNull($this->helper->getAuthorizedQuote('4189563'));
    }

    public function testGetAuthorizedQuoteReturnsQuoteForMaskedId(): void
    {
        $this->setupMask(4189563);
        $quote = $this->buildQuoteMock(4189563, null);
        $this->cartRepositoryMock->method('get')->with(4189563)->willReturn($quote);

        $this->assertSame($quote, $this->helper->getAuthorizedQuote('maskedguesttoken123'));
    }

    public function testGetAuthorizedQuoteReturnsNullWhenQuoteMissing(): void
    {
        $this->cartRepositoryMock->method('get')
            ->willThrowException(new NoSuchEntityException(__('missing')));
        $this->assertNull($this->helper->getAuthorizedQuote('123456'));
    }

    public function testGetAuthorizedQuoteReturnsNullForEmptyId(): void
    {
        $this->assertNull($this->helper->getAuthorizedQuote(null));
        $this->assertNull($this->helper->getAuthorizedQuote(''));
    }

    public function testFindOrderByQuoteIdReturnsNullWhenTheQuoteHasNoOrder(): void
    {
        $this->setupOrderCollection(4189563, 0, null);

        $this->assertNull($this->helper->findOrderByQuoteId(4189563));
    }

    public function testFindOrderByQuoteIdReturnsTheOrderForTheQuote(): void
    {
        $orderMock = $this->buildOrderMock(42, 'W001369548', 90483, 'a@example.com', '2026-12-08 12:00:00');
        $quoteMock = $this->buildOwnedQuoteMock(4189563, 90483, 'a@example.com', '2026-12-08 11:00:00');
        $this->setupOrderCollection(4189563, 1, $orderMock);

        $this->assertSame($orderMock, $this->helper->findOrderByQuoteId(4189563, $quoteMock));
    }

    /**
     * The webhook and the browser can both place a quote. The newest order is the one just paid.
     */
    public function testFindOrderByQuoteIdReturnsTheNewestOfDuplicateOrders(): void
    {
        $newest = $this->buildOrderMock(43, 'W001369549', 90483, 'a@example.com', '2026-12-08 12:00:00');
        $quoteMock = $this->buildOwnedQuoteMock(4189563, 90483, 'a@example.com', '2026-12-08 11:00:00');
        $this->setupOrderCollection(4189563, 2, $newest);

        $this->assertSame($newest, $this->helper->findOrderByQuoteId(4189563, $quoteMock));
    }

    public function testFindOrderByQuoteIdReturnsNullWhenTheLookupFails(): void
    {
        $this->orderCollectionFactoryMock->method('create')
            ->willThrowException(new \RuntimeException('db gone'));

        $this->assertNull($this->helper->findOrderByQuoteId(4189563));
    }

    public function testFindOrderByQuoteIdIgnoresAnotherCustomersOrder(): void
    {
        $orderMock = $this->buildOrderMock(7, 'W001402385', 34767, 'other@example.com', '2026-11-23 16:40:16');
        $quoteMock = $this->buildOwnedQuoteMock(4189563, 90483, 'shopper@example.com', '2026-12-08 11:00:00');
        $this->setupOrderCollection(4189563, 1, $orderMock);

        $this->assertNull($this->helper->findOrderByQuoteId(4189563, $quoteMock));
    }

    public function testOrderBelongsToQuoteUsesBillingEmailForGuests(): void
    {
        $order = $this->buildOrderMock(7, 'W001402385', null, 'other@example.com', '2026-12-08 12:00:00');
        $quote = $this->buildOwnedQuoteMock(4189563, null, null, '2026-12-08 11:00:00', 'shopper@example.com');

        $this->assertFalse($this->helper->orderBelongsToQuote($order, $quote));
    }

    public function testOrderBelongsToQuoteWhenSameCustomerIdHasADifferentEmail(): void
    {
        $order = $this->buildOrderMock(7, 'W001369548', 90483, 'old@example.com', '2026-12-08 12:00:00');
        $quote = $this->buildOwnedQuoteMock(4189563, 90483, 'new@example.com', '2026-12-08 11:00:00');

        $this->assertTrue($this->helper->orderBelongsToQuote($order, $quote));
    }

    public function testOrderBelongsToQuoteRejectsAnOrderOlderThanTheQuote(): void
    {
        $order = $this->buildOrderMock(7, 'W001369548', 90483, 'a@example.com', '2026-11-01 00:00:00');
        $quote = $this->buildOwnedQuoteMock(4189563, 90483, 'a@example.com', '2026-12-08 11:00:00');

        $this->assertFalse($this->helper->orderBelongsToQuote($order, $quote));
    }

    public function testOrderBelongsToQuoteRejectsIdentifiedOrderOnAnonymousCart(): void
    {
        $order = $this->buildOrderMock(7, 'W001402385', 34767, 'other@example.com', '2026-12-08 12:00:00');
        $quote = $this->buildOwnedQuoteMock(4189563, null, null, '2026-12-08 11:00:00');

        $this->assertFalse($this->helper->orderBelongsToQuote($order, $quote));
    }

    public function testOrderBelongsToQuoteMatchesGuestBillingEmail(): void
    {
        $order = $this->buildOrderMock(7, 'W001369548', null, 'Shopper@Example.com', '2026-12-08 12:00:00');
        $quote = $this->buildOwnedQuoteMock(4189563, null, null, '2026-12-08 11:00:00', 'shopper@example.com');

        $this->assertTrue($this->helper->orderBelongsToQuote($order, $quote));
    }

    public function testOrderBelongsToQuoteWhenNeitherSideHasIdentity(): void
    {
        $order = $this->buildOrderMock(7, 'W001369548', null, null, '2026-12-08 12:00:00');
        $quote = $this->buildOwnedQuoteMock(4189563, null, null, '2026-12-08 11:00:00');

        $this->assertTrue($this->helper->orderBelongsToQuote($order, $quote));
    }

    public function testFindOrderByQuoteIdKeepsTheOrderWhenTheQuoteCannotBeLoaded(): void
    {
        $orderMock = $this->buildOrderMock(42, 'W001369548', 90483, 'a@example.com', '2026-12-08 12:00:00');
        $this->setupOrderCollection(4189563, 1, $orderMock);
        $this->cartRepositoryMock->method('get')
            ->willThrowException(new NoSuchEntityException(__('No such entity')));

        $this->assertSame($orderMock, $this->helper->findOrderByQuoteId(4189563));
    }

    public function testOrderCarriesPaymentIdMatchesLastTransId(): void
    {
        $payment = $this->getMockBuilder(\Magento\Sales\Model\Order\Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getLastTransId', 'getTransactionId', 'getAdditionalInformation'])
            ->getMock();
        $payment->method('getLastTransId')->willReturn('pay-abc');
        $payment->method('getTransactionId')->willReturn(null);
        $payment->method('getAdditionalInformation')->willReturn(null);

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPayment'])
            ->getMock();
        $order->method('getPayment')->willReturn($payment);

        $this->assertTrue($this->helper->orderCarriesPaymentId($order, 'pay-abc'));
        $this->assertFalse($this->helper->orderCarriesPaymentId($order, 'pay-other'));
        $this->assertFalse($this->helper->orderCarriesPaymentId($order, ''));
    }

    /**
     * The query is checked, not just stubbed, so a dropped filter or a reversed sort fails.
     *
     * @param Order|MockObject|null $firstItem
     * @return OrderCollection|MockObject
     */
    private function setupOrderCollection(int $expectedQuoteId, int $size, $firstItem)
    {
        $collectionMock = $this->getMockBuilder(OrderCollection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addFieldToFilter', 'setOrder', 'setPageSize', 'getSize', 'getFirstItem'])
            ->getMock();
        $collectionMock->expects($this->once())
            ->method('addFieldToFilter')
            ->with('quote_id', $expectedQuoteId)
            ->willReturnSelf();
        $collectionMock->expects($this->once())
            ->method('setOrder')
            ->with('entity_id', 'DESC')
            ->willReturnSelf();
        $collectionMock->expects($this->once())
            ->method('setPageSize')
            ->with(1)
            ->willReturnSelf();
        $collectionMock->method('getSize')->willReturn($size);
        $collectionMock->method('getFirstItem')->willReturn($firstItem);

        $this->orderCollectionFactoryMock->method('create')->willReturn($collectionMock);

        return $collectionMock;
    }

    /**
     * @param int|string|null $customerId
     * @param string|null $customerEmail
     * @param string|null $createdAt
     * @return Order|MockObject
     */
    private function buildOrderMock(int $id, string $incrementId, $customerId = null, $customerEmail = null, $createdAt = null)
    {
        $orderMock = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getIncrementId', 'getCustomerId', 'getCustomerEmail', 'getCreatedAt'])
            ->getMock();
        $orderMock->method('getId')->willReturn($id);
        $orderMock->method('getIncrementId')->willReturn($incrementId);
        $orderMock->method('getCustomerId')->willReturn($customerId);
        $orderMock->method('getCustomerEmail')->willReturn($customerEmail);
        $orderMock->method('getCreatedAt')->willReturn($createdAt);
        return $orderMock;
    }

    /**
     * @param int|string|null $customerId
     * @param string|null $customerEmail
     * @param string|null $createdAt
     * @param string|null $billingEmail
     * @return Quote|MockObject
     */
    private function buildOwnedQuoteMock(
        int $id,
        $customerId,
        $customerEmail,
        $createdAt,
        $billingEmail = null
    ) {
        $quoteMock = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getBillingAddress', 'getShippingAddress', 'getCreatedAt'])
            ->addMethods(['getCustomerId', 'getCustomerEmail'])
            ->getMock();
        $quoteMock->method('getId')->willReturn($id);
        $quoteMock->method('getCustomerId')->willReturn($customerId);
        $quoteMock->method('getCustomerEmail')->willReturn($customerEmail);
        $quoteMock->method('getCreatedAt')->willReturn($createdAt);

        $billing = null;
        if ($billingEmail !== null) {
            $billing = $this->getMockBuilder(\Magento\Quote\Model\Quote\Address::class)
                ->disableOriginalConstructor()
                ->onlyMethods(['getEmail'])
                ->getMock();
            $billing->method('getEmail')->willReturn($billingEmail);
        }
        $quoteMock->method('getBillingAddress')->willReturn($billing);
        $quoteMock->method('getShippingAddress')->willReturn(null);

        return $quoteMock;
    }

    private function setupMask(?int $realQuoteId): void
    {
        $maskMock = $this->getMockBuilder(QuoteIdMask::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['load'])
            ->addMethods(['getQuoteId'])
            ->getMock();
        $maskMock->method('load')->willReturnSelf();
        $maskMock->method('getQuoteId')->willReturn($realQuoteId);
        $this->quoteIdMaskFactoryMock->method('create')->willReturn($maskMock);
    }

    /**
     * @param int|null $customerId
     * @return Quote|MockObject
     */
    private function buildQuoteMock(int $id, $customerId)
    {
        // getCustomerId is a magic data accessor on Quote — addMethods, not onlyMethods.
        $quoteMock = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId'])
            ->addMethods(['getCustomerId'])
            ->getMock();
        $quoteMock->method('getId')->willReturn($id);
        $quoteMock->method('getCustomerId')->willReturn($customerId);
        return $quoteMock;
    }
}

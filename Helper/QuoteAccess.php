<?php

namespace PayStand\PayStandMagento\Helper;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Psr\Log\LoggerInterface;

/**
 * Shared quote-id resolution, request-ownership authorization, and order lookup
 * for the checkout AJAX endpoints (orderstatus, quotepaymentstatus,
 * savepaymentdata).
 *
 * Authorization model:
 * - A masked (non-numeric) quote id is an unguessable capability token that
 *   Magento only ever hands to the guest session that owns the cart, so
 *   presenting it proves ownership.
 * - A numeric quote id is guessable/sequential, so the caller must prove
 *   ownership through their session: either the logged-in customer owns the
 *   quote, or the current checkout session is on that exact quote.
 *
 * Endpoints fail closed on authorization: an unauthorized caller receives the
 * same generic "nothing here" response as a nonexistent quote, so probing
 * sequential ids leaks no payment, order, or cart information.
 */
class QuoteAccess
{
    /** @var QuoteIdMaskFactory */
    private $quoteIdMaskFactory;

    /** @var CartRepositoryInterface */
    private $cartRepository;

    /** @var CustomerSession */
    private $customerSession;

    /** @var CheckoutSession */
    private $checkoutSession;

    /** @var OrderCollectionFactory */
    private $orderCollectionFactory;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        QuoteIdMaskFactory $quoteIdMaskFactory,
        CartRepositoryInterface $cartRepository,
        CustomerSession $customerSession,
        CheckoutSession $checkoutSession,
        OrderCollectionFactory $orderCollectionFactory,
        LoggerInterface $logger
    ) {
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->cartRepository = $cartRepository;
        $this->customerSession = $customerSession;
        $this->checkoutSession = $checkoutSession;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->logger = $logger;
    }

    /**
     * Resolve a real numeric quote_id from an incoming id.
     * Numeric ids are returned as-is; masked (guest) ids are translated.
     *
     * @param string|int $incomingId
     * @return int
     * @throws NoSuchEntityException when the masked id cannot be resolved
     */
    public function resolveRealQuoteId($incomingId): int
    {
        if (is_numeric($incomingId)) {
            return (int)$incomingId;
        }

        $mask = $this->quoteIdMaskFactory->create()->load($incomingId, 'masked_id');
        $realId = (int)$mask->getQuoteId();

        if ($realId <= 0) {
            throw new NoSuchEntityException(__('Could not resolve masked quote id.'));
        }

        return $realId;
    }

    /**
     * Resolve, load, and authorize a quote for the current request.
     *
     * @param string|int $incomingId Raw id from the request (numeric or masked)
     * @return \Magento\Quote\Api\Data\CartInterface|null The quote, or null when
     *         it does not exist or the current session is not allowed to see it.
     */
    public function getAuthorizedQuote($incomingId)
    {
        if (!$incomingId) {
            return null;
        }

        $cameFromMaskedId = !is_numeric($incomingId);

        try {
            $realQuoteId = $this->resolveRealQuoteId($incomingId);
            $quote = $this->cartRepository->get($realQuoteId);
        } catch (\Exception $e) {
            $this->logger->info(
                'QUOTEACCESS >>>>>> Could not resolve/load quote: ' . $e->getMessage(),
                ['incoming_quote' => $incomingId]
            );
            return null;
        }

        if (!$this->canAccess($quote, $cameFromMaskedId)) {
            $this->logger->warning(
                'QUOTEACCESS >>>>>> Session does not own quote; denying access',
                ['quote_id' => $quote->getId()]
            );
            return null;
        }

        return $quote;
    }

    /**
     * Does the current request context own this quote?
     *
     * @param \Magento\Quote\Api\Data\CartInterface $quote
     * @param bool $cameFromMaskedId Whether the caller presented a masked id
     * @return bool
     */
    public function canAccess($quote, bool $cameFromMaskedId): bool
    {
        // A masked id is an unguessable capability token — presenting it proves
        // ownership of the guest cart it maps to.
        if ($cameFromMaskedId) {
            return true;
        }

        // Numeric id: the logged-in customer must own the quote...
        $quoteCustomerId = (int)$quote->getCustomerId();
        if ($quoteCustomerId
            && $this->customerSession->isLoggedIn()
            && (int)$this->customerSession->getCustomerId() === $quoteCustomerId
        ) {
            return true;
        }

        // ...or the current checkout session must be on this exact quote.
        try {
            if ((int)$this->checkoutSession->getQuoteId() === (int)$quote->getId()) {
                return true;
            }
        } catch (\Exception $e) {
            // Session unavailable — fall through to deny.
        }

        return false;
    }

    /**
     * Email for this cart: quote email, then billing, then shipping.
     * Guests often have no quote.customer_email until placeOrder copies it.
     *
     * @param \Magento\Quote\Api\Data\CartInterface|\Magento\Quote\Model\Quote $quote
     * @return string
     */
    public function resolveQuoteCustomerEmail($quote): string
    {
        $email = strtolower(trim((string)$quote->getCustomerEmail()));
        if ($email !== '') {
            return $email;
        }

        try {
            $billing = $quote->getBillingAddress();
            if ($billing) {
                $email = strtolower(trim((string)$billing->getEmail()));
                if ($email !== '') {
                    return $email;
                }
            }
        } catch (\Throwable $e) {
            // Address load can fail on a bare mock or a broken quote.
        }

        try {
            $shipping = $quote->getShippingAddress();
            if ($shipping) {
                return strtolower(trim((string)$shipping->getEmail()));
            }
        } catch (\Throwable $e) {
            // Same as billing.
        }

        return '';
    }

    /**
     * True when the order is proven to belong to this cart/customer.
     *
     * Same customer id still counts when the email changed. Different emails, or
     * different customer ids, do not. An order older than the quote cannot be
     * from this cart. An anonymous cart does not match an identified order
     * (shared quote_id risk). Only when both sides lack identity does the age
     * rule alone decide.
     *
     * @param Order $order
     * @param \Magento\Quote\Api\Data\CartInterface|\Magento\Quote\Model\Quote $quote
     * @return bool
     */
    public function orderBelongsToQuote(Order $order, $quote): bool
    {
        $orderCreated = strtotime((string)$order->getCreatedAt());
        $quoteCreated = strtotime((string)$quote->getCreatedAt());
        if ($orderCreated > 0 && $quoteCreated > 0 && $orderCreated < $quoteCreated) {
            return false;
        }

        $orderCustomerId = (int)$order->getCustomerId();
        $quoteCustomerId = (int)$quote->getCustomerId();
        if ($orderCustomerId > 0 && $quoteCustomerId > 0) {
            return $orderCustomerId === $quoteCustomerId;
        }

        $orderEmail = strtolower(trim((string)$order->getCustomerEmail()));
        $quoteEmail = $this->resolveQuoteCustomerEmail($quote);
        if ($orderEmail !== '' && $quoteEmail !== '') {
            return $orderEmail === $quoteEmail;
        }

        $quoteHasIdentity = $quoteCustomerId > 0 || $quoteEmail !== '';
        $orderHasIdentity = $orderCustomerId > 0 || $orderEmail !== '';
        if (!$quoteHasIdentity && $orderHasIdentity) {
            return false;
        }

        return true;
    }

    /**
     * True when this Magento order already carries the Paystand payment id.
     */
    public function orderCarriesPaymentId(Order $order, string $paymentId): bool
    {
        if ($paymentId === '') {
            return false;
        }

        try {
            $payment = $order->getPayment();
        } catch (\Throwable $e) {
            return false;
        }
        if (!$payment) {
            return false;
        }

        $candidates = [
            (string)$payment->getLastTransId(),
            (string)$payment->getTransactionId(),
            (string)$payment->getAdditionalInformation('paystand_payment_id'),
            (string)$payment->getAdditionalInformation('paystand_transaction_id'),
        ];

        return in_array($paymentId, $candidates, true);
    }

    /**
     * Newest sales order for this quote id, with no ownership filter.
     *
     * @return Order|null
     */
    public function newestOrderForQuoteId(int $quoteId)
    {
        return $this->loadNewestOrderForQuoteId($quoteId);
    }

    /**
     * Order whose payment last_trans_id is this Paystand payment id, if any.
     *
     * @return Order|null
     */
    public function findOrderByPaystandPaymentId(string $paymentId)
    {
        if ($paymentId === '') {
            return null;
        }

        try {
            $collection = $this->orderCollectionFactory->create();
            $paymentTable = $collection->getTable('sales_order_payment');
            $collection->getSelect()
                ->join(
                    ['pspay' => $paymentTable],
                    'main_table.entity_id = pspay.parent_id',
                    []
                )
                ->where('pspay.last_trans_id = ?', $paymentId)
                ->order('main_table.entity_id DESC')
                ->limit(1);

            $order = $collection->getFirstItem();
            if ($order && $order->getId()) {
                return $order;
            }
        } catch (\Exception $e) {
            $this->logger->error(
                'QUOTEACCESS >>>>>> Error looking up order by payment id: ' . $e->getMessage(),
                ['payment_id' => $paymentId]
            );
        }

        return null;
    }

    /**
     * The newest sales order for this quote id that belongs to this cart.
     *
     * A shared quote id can point at another customer's order. That order must
     * not be returned to checkout, the success page, or the webhook.
     *
     * @param int $quoteId
     * @param \Magento\Quote\Api\Data\CartInterface|\Magento\Quote\Model\Quote|null $quote
     *        When null, the quote is loaded by id for the ownership check.
     * @return Order|null
     */
    public function findOrderByQuoteId(int $quoteId, $quote = null)
    {
        $order = $this->newestOrderForQuoteId($quoteId);
        if (!$order) {
            return null;
        }

        if ($quote === null) {
            try {
                $quote = $this->cartRepository->get($quoteId);
            } catch (\Exception $e) {
                // Quote gone: keep the order. Success-page repair still needs it.
                return $order;
            }
        }

        if ($this->orderBelongsToQuote($order, $quote)) {
            return $order;
        }

        $this->reportForeignOrder($quote, $order);
        return null;
    }

    /**
     * @param int $quoteId
     * @return Order|null
     */
    private function loadNewestOrderForQuoteId(int $quoteId)
    {
        try {
            $collection = $this->orderCollectionFactory->create()
                ->addFieldToFilter('quote_id', $quoteId)
                ->setOrder('entity_id', 'DESC')
                ->setPageSize(1);

            if ($collection->getSize() > 0) {
                return $collection->getFirstItem();
            }
        } catch (\Exception $e) {
            $this->logger->error(
                'QUOTEACCESS >>>>>> Error looking up order by quote id: ' . $e->getMessage(),
                ['quote_id' => $quoteId]
            );
        }

        return null;
    }

    /**
     * Magento log + CloudLogger when a shared quote_id pointed at another customer's order.
     *
     * @param \Magento\Quote\Api\Data\CartInterface|\Magento\Quote\Model\Quote $quote
     * @param Order $order
     * @param string $via Lookup path for the Magento warning (checkout, webhook, …)
     * @return void
     */
    public function reportForeignOrder($quote, Order $order, string $via = 'quote lookup'): void
    {
        $incrementId = (string)$order->getIncrementId();
        $this->logger->warning(
            'QUOTEACCESS >>>>>> Ignored order for a different customer via ' . $via
            . '. quote_id=' . $quote->getId()
            . ' increment_id=' . $incrementId
        );

        try {
            CloudLogger::ship(CloudLogger::EVENT_RECHARGE_GUARD_MISMATCH, [
                'quote_id'      => (string)$quote->getId(),
                'error_message' => 'increment_id=' . $incrementId . ' via=' . $via,
            ]);
        } catch (\Throwable $e) {
            // Telemetry must never disturb checkout or the webhook.
        }
    }
}

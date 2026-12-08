<?php

namespace PayStand\PayStandMagento\Controller\Checkout;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Psr\Log\LoggerInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Session\SessionManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use PayStand\PayStandMagento\Helper\QuoteAccess;

/**
 * QuotePaymentStatus Controller
 *
 * Read-only endpoint the frontend calls BEFORE opening the Paystand widget, to
 * refuse initiating a second payment for a cart that has already been paid.
 *
 * The Paystand widget captures the payment before the Magento order exists. If
 * placeOrder then fails to convert the paid quote into an order, the shopper is
 * left with an active, already-paid quote and may pay a second time. This
 * endpoint reports whether a posted payment (or a resulting order) already
 * exists for the quote, so checkout can short-circuit instead of collecting a
 * second payment.
 *
 * Authorization: the quote id is resolved and authorized against the current
 * session via QuoteAccess. Unauthorized or unknown quotes receive the same
 * generic "not paid" response, so sequential ids cannot be probed for other
 * customers' payment ids or order numbers. (For the legitimate shopper this is
 * also the fail-open behavior: the guard never blocks a first payment.)
 *
 * Response shape:
 *   {
 *     "success": true,
 *     "alreadyPaid": bool,          // a posted payment OR this customer's order exists
 *     "paymentId": string|null,     // recorded Paystand payment id, if any
 *     "orderExists": bool,
 *     "incrementId": string|null
 *   }
 */
class QuotePaymentStatus extends Action
{
    /** @var LoggerInterface */
    protected $logger;

    /** @var JsonFactory */
    protected $resultJsonFactory;

    /** @var QuoteAccess */
    protected $quoteAccess;

    /** @var SessionManagerInterface */
    protected $sessionManager;

    /**
     * @param Context $context
     * @param LoggerInterface $logger
     * @param JsonFactory $resultJsonFactory
     * @param QuoteAccess $quoteAccess
     * @param SessionManagerInterface $sessionManager
     */
    public function __construct(
        Context $context,
        LoggerInterface $logger,
        JsonFactory $resultJsonFactory,
        QuoteAccess $quoteAccess,
        SessionManagerInterface $sessionManager
    ) {
        $this->logger = $logger;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->quoteAccess = $quoteAccess;
        $this->sessionManager = $sessionManager;
        parent::__construct($context);
    }

    /**
     * Persist and close the session as soon as it has been read.
     *
     * This endpoint runs while a payment is being taken. Holding the session open
     * until the response would let this request write its own stale copy back
     * over values another request writes in the meantime.
     *
     * @return void
     */
    private function releaseSession(): void
    {
        try {
            $this->sessionManager->writeClose();
        } catch (\Throwable $e) {
            $this->logger->error('QUOTEPAYMENTSTATUS >>>>>> Could not close session: ' . $e->getMessage());
        }
    }

    /**
     * Controller entrypoint.
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        $quoteIdIncoming = $this->getRequest()->getParam('quote');
        if (!$quoteIdIncoming) {
            $rawInput = file_get_contents('php://input');
            $data = json_decode($rawInput, true);
            $quoteIdIncoming = is_array($data) ? ($data['quote'] ?? null) : null;
        }

        // Resolve + authorize against the current session. Missing, unknown, and
        // unauthorized quotes all get the identical generic response: fail closed
        // for information disclosure, fail open for the legitimate first payment.
        $quote = $quoteIdIncoming ? $this->quoteAccess->getAuthorizedQuote($quoteIdIncoming) : null;

        // Nothing below this point reads or writes the session.
        $this->releaseSession();

        if (!$quote) {
            return $result->setData($this->notPaid());
        }

        $paymentId = $quote->getData('paystand_payment_id');

        $order = $this->quoteAccess->findOrderByQuoteId((int)$quote->getId());
        $orderForThisCustomer = $this->orderForThisCustomer($order, $quote);
        $orderExists = $orderForThisCustomer !== null;
        $incrementId = $orderExists ? (string)$orderForThisCustomer->getIncrementId() : null;

        $alreadyPaid = !empty($paymentId) || $orderExists;

        return $result->setData([
            'success'     => true,
            'alreadyPaid' => $alreadyPaid,
            'paymentId'   => !empty($paymentId) ? (string)$paymentId : null,
            'orderExists' => $orderExists,
            'incrementId' => $incrementId
        ]);
    }

    /**
     * The order on this quote id, when it belongs to this cart's customer.
     *
     * A shared quote id can point at another customer's order. That order must
     * not block checkout and must not be returned. Same customer id still
     * counts when the email changed. Different emails, or different customer
     * ids, do not. Missing identity keeps the old block.
     *
     * @param Order|null $order
     * @param Quote $quote
     * @return Order|null
     */
    private function orderForThisCustomer($order, Quote $quote)
    {
        if (!$order || !$order->getId()) {
            return null;
        }

        if ($this->orderBelongsToQuote($order, $quote)) {
            return $order;
        }

        $this->logger->warning(
            'QUOTEPAYMENTSTATUS >>>>>> Ignored order for a different customer.'
            . ' quote_id=' . $quote->getId()
            . ' increment_id=' . $order->getIncrementId()
        );

        return null;
    }

    /**
     * True when the order is not proven to belong to a different customer.
     *
     * @param Order $order
     * @param Quote $quote
     * @return bool
     */
    private function orderBelongsToQuote(Order $order, Quote $quote): bool
    {
        $orderCustomerId = (int)$order->getCustomerId();
        $quoteCustomerId = (int)$quote->getCustomerId();
        if ($orderCustomerId > 0 && $quoteCustomerId > 0 && $orderCustomerId === $quoteCustomerId) {
            return true;
        }

        $orderEmail = strtolower(trim((string)$order->getCustomerEmail()));
        $quoteEmail = strtolower(trim((string)$quote->getCustomerEmail()));
        if ($orderEmail !== '' && $quoteEmail !== '' && $orderEmail !== $quoteEmail) {
            return false;
        }

        // Same customer id already returned. Any remaining pair of ids is a mismatch.
        if ($orderCustomerId > 0 && $quoteCustomerId > 0) {
            return false;
        }

        return true;
    }

    /**
     * The "no prior payment" response used on every fail-open path.
     *
     * @return array
     */
    private function notPaid(): array
    {
        return [
            'success'     => true,
            'alreadyPaid' => false,
            'paymentId'   => null,
            'orderExists' => false,
            'incrementId' => null
        ];
    }
}

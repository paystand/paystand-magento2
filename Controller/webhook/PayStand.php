<?php

namespace PayStand\PayStandMagento\Controller\Webhook;

use \Magento\Framework\App\Config\ScopeConfigInterface as ScopeConfig;
use \Magento\Quote\Model\QuoteIdMaskFactory as QuoteIdMaskFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Framework\Lock\LockManagerInterface;
use \stdClass;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface as BuilderInterface;
use Magento\Sales\Model\Order;
use PayStand\PayStandMagento\Exception\CapturedCartChangedException;
use PayStand\PayStandMagento\Helper\CaptureSnapshot;
use PayStand\PayStandMagento\Helper\CloudLogger;
use PayStand\PayStandMagento\Helper\QuoteAccess;
use PayStand\PayStandMagento\Model\Config\Source\PaymentStatus;
use PayStand\PayStandMagento\Model\PaymentAmountGate;
use PayStand\PayStandMagento\Model\PaystandPaymentReader;

/**
 * Webhook Receiver Controller for Paystand
 */
class Paystand extends \Magento\Framework\App\Action\Action
{

    // Get configuration from Paystand's payment method settings & set constants
    const PUBLISHABLE_KEY = 'payment/paystandmagento/publishable_key';
    const CHECKOUT_PRESET_KEY = 'payment/paystandmagento/checkout_preset_key';
    const CUSTOMER_ID = 'payment/paystandmagento/customer_id';
    const UPDATE_ORDER_ON = 'payment/paystandmagento/update_order_on';
    const STORE_SCOPE = \Magento\Store\Model\ScopeInterface::SCOPE_STORE;

    /**
     * Stop requesting redelivery for an unplaceable quote after this long. A late
     * success would create an order at stale prices, possibly after a refund.
     */
    const RESCUE_ABANDON_AFTER_HOURS = 24;

    /** Time between order lookups while the webhook waits for checkout. */
    const ORDER_POLL_SECONDS = 1;

    /**
     * An order without an invoice is updated only after this wait. Checkout saves the new
     * order again after the place-order observer, and that save would undo an earlier update.
     */
    const FIRST_UPDATE_SECONDS = 10;

    /** An order that appears late also gets this long for checkout's last save. */
    const ORDER_SETTLE_SECONDS = 3;

    /**
     * Longest wait for checkout to place the order. After it, the webhook places the order
     * itself, so a shorter wait can race a slow browser into a second order.
     */
    const ORDER_WAIT_SECONDS = 19;

    /** invoiceWhenAmountMatches() results, next to PaymentAmountGate's hold outcomes. */
    private const INVOICED = 'invoiced';
    private const NOT_INVOICEABLE = 'not_invoiceable';

    /** @var \Psr\Log\LoggerInterface */
    protected $_logger;

    /** @var \Magento\Quote\Model\QuoteIdMaskFactory */
    protected $_quoteIdMaskFactory;

    /** @var \Magento\Framework\App\Request\Http */
    protected $_request;

    /** @var \Magento\Framework\Controller\Result\JsonFactory */
    protected $_jsonResultFactory;

    /** @var \Magento\Framework\App\Config\ScopeConfigInterface */
    protected $scopeConfig;

    /** @var \Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface */
    protected $_builderInterface;

    /** @var \Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory */
    protected $_invoiceCollectionFactory;

    /** @var \Magento\Sales\Model\Service\InvoiceService */
    protected $_invoiceService;

    /** @var \Magento\Framework\DB\TransactionFactory */
    protected $_transactionFactory;

    /** @var \Magento\Sales\Api\InvoiceRepositoryInterface */
    protected $_invoiceRepository;

    /** @var \Magento\Sales\Api\OrderRepositoryInterface */
    protected $_orderRepository;

    protected $error;
    protected $errno;
    protected $updateOrderOn;

    /** @var CartRepositoryInterface */
    private $cartRepository;

    /** @var CartManagementInterface */
    private $cartManagement;

    /** @var LockManagerInterface */
    private $lockManager;

    /** @var \PayStand\PayStandMagento\Helper\QuoteShipping */
    private $quoteShipping;

    /** @var \PayStand\PayStandMagento\Helper\CaptureSnapshot */
    private $captureSnapshot;

    /** @var PaymentAmountGate */
    private $amountGate;

    /** @var PaystandPaymentReader */
    private $paymentReader;

    /** @var QuoteAccess */
    private $quoteAccess;

    /**
     * Why the last createOrderFromQuote() failed. 'terminal' means Magento rejected
     * the cart itself, so retrying the same cart fails the same way. 'paymentFailed'
     * means Paystand reports the payment failed, so no delivery can place an order.
     *
     * @var array{terminal: bool, refused?: bool, paymentFailed?: bool, message: string}|null
     */
    private $lastRescueFailure = null;

    /**
     * Another customer's order that findOrder skipped on this quote_id. Rescue places
     * only for a payment made after it; an older payment may belong to that order.
     *
     * @var Order|null
     */
    private $ignoredForeignOrder = null;

    /**
     * Paystand payment id for the current webhook delivery. Used to decide whether a
     * foreign order on a shared quote_id is still the right order to update.
     *
     * @var string
     */
    private $currentDeliveryPaymentId = '';

    /**
     * Why the last status read returned null. Included in rescue_status_unverified.
     *
     * @var string|null
     */
    private $lastStatusReadReason = null;

    /**
     * Token this delivery was verified with. The rescue reuses it to read the
     * payment's current status.
     *
     * @var string|null
     */
    private $paystandAccessToken = null;

    /**
     * @param \Magento\Framework\App\Action\Context $context ,
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Psr\Log\LoggerInterface $logger,
        \Magento\Framework\App\Request\Http $request,
        \Magento\Framework\Controller\Result\JsonFactory $jsonResultFactory,
        \Magento\Framework\ObjectManagerInterface $objectManager,
        QuoteIdMaskFactory $quoteIdMaskFactory,
        ScopeConfig $scopeConfig,
        BuilderInterface $builderInterface,
        \Magento\Sales\Model\ResourceModel\Order\Invoice\CollectionFactory $invoiceCollectionFactory,
        \Magento\Sales\Model\Service\InvoiceService $invoiceService,
        \Magento\Framework\DB\TransactionFactory $transactionFactory,
        \Magento\Sales\Api\InvoiceRepositoryInterface $invoiceRepository,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        CartRepositoryInterface $cartRepository,
        CartManagementInterface $cartManagement,
        LockManagerInterface $lockManager,
        \PayStand\PayStandMagento\Helper\QuoteShipping $quoteShipping,
        \PayStand\PayStandMagento\Helper\CaptureSnapshot $captureSnapshot,
        PaymentAmountGate $amountGate,
        PaystandPaymentReader $paymentReader,
        QuoteAccess $quoteAccess
    ) {
        $this->_logger = $logger;
        $this->_request = $request;
        $this->_jsonResultFactory = $jsonResultFactory;
        $this->_objectManager = $objectManager;
        $this->_quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->scopeConfig = $scopeConfig;
        $this->_builderInterface = $builderInterface;
        $this->_invoiceCollectionFactory = $invoiceCollectionFactory;
        $this->_invoiceService = $invoiceService;
        $this->_transactionFactory = $transactionFactory;
        $this->_invoiceRepository = $invoiceRepository;
        $this->_orderRepository = $orderRepository;
        $this->cartRepository = $cartRepository;
        $this->cartManagement = $cartManagement;
        $this->lockManager = $lockManager;
        $this->quoteShipping = $quoteShipping;
        $this->captureSnapshot = $captureSnapshot;
        $this->amountGate = $amountGate;
        $this->paymentReader = $paymentReader;
        $this->quoteAccess = $quoteAccess;
        $this->updateOrderOn = $this->scopeConfig->getValue(self::UPDATE_ORDER_ON, self::STORE_SCOPE);
        parent::__construct($context);
    }

    /**
     * Receives webhook events from Roadrunner
     */
    public function execute()
    {
        // Start and Initialize http response
        $result = $this->_jsonResultFactory->create();
        $this->_logger->debug('>>>>> PAYSTAND-START: paystandmagento/webhook/paystand endpoint was hit');
        // Get body content from request
        $body = (!empty($this->_request->getContent()))
            ? $this->_request->getContent() : $this->getRequest()->getContent();
        if ($body == null) {
            $this->_logger->error('>>>>> PAYSTAND-ERROR: error retrieving the body from webhook');
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_INTERNAL_ERROR);
            $result->setData(['error_message' => __('error retrieving the body from webhook')]);
            return $result;
        }
        $json = json_decode($body);
        $this->_logger->debug(">>>>> PAYSTAND-REQUEST-RECEIVED: " . json_encode($json));

        // Log webhook start now that we have the parsed payload
        try {
            CloudLogger::ship(CloudLogger::EVENT_WEBHOOK_START, [
                'quote_id'      => $json->resource->meta->quote ?? '',
                'payment_id'    => $json->resource->id ?? '',
                'error_message' => 'Webhook started',
            ]);
        } catch (\Throwable $e) {
            // CloudLogger failure — silently ignored to protect payment flow
        }

        // Verify the received event is a Paystand-Magento request
        if (!isset($json->resource->meta->source) || ($json->resource->meta->source != "magento 2")) {
            $this->_logger->debug('>>>>> PAYSTAND-FINISH: not a Paystand-Magento request');
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
            $result->setData(
                ['success_message' => __('Event finished: Not a Paystand-Magento request')]
            );
            return $result;
        }

        // Verify the event is payment related
        if (!isset($json->resource->object) || $json->resource->object != "payment") {
          $this->_logger->debug('>>>>> PAYSTAND-EVENT-VERIFICATION-FINISH: Not a payment event');
          $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
          $result->setData(
              ['success_message' => __('Event verified, not a payment, no further action')]
          );
          return $result;
        }

        // Get an access_token from Paystand using CLIENT_ID & CLIENT_SECRET
        $access_token = $this->getPaystandAccessToken();
        if ($access_token == null) {
            $this->_logger->error(
                '>>>>> PAYSTAND-ERROR: access_token could not be retrieved, check your Paystand configuration'
            );
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_BAD_REQUEST);
            $result->setData(
                [
                    'error_message' => __('access_token could not be retrieved from Paystand')
                ]
            );
            return $result;
        }
        $this->paystandAccessToken = $access_token;

        // Verify received Event is valid with Paystand
        if (!$this->verifyPaystandEvent($access_token, $json)) {
          $this->_logger->error('>>>>> PAYSTAND-ERROR: Event verification failed');
          $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_BAD_REQUEST);
          $result->setData(['error_message' => __('Event verification failed')]);
          return $result;
        }

        $updateOrderOn = $this->updateOrderOn;
        $this->_logger->debug(">>>>> PAYSTAND-UPDATE-ORDER-ON: '{$updateOrderOn}'");
        $psPaymentStatus = $json->resource->status;
        $this->_logger->debug(">>>>> PAYSTAND-PAYMENT-STATUS: '{$psPaymentStatus}'");

        // Define statuses that should trigger order updates
        $processableStatuses = [$updateOrderOn, 'failed', 'processing', 'posted', 'paid'];
        
        // Verify if the payment status should trigger an order update
        if (!in_array($psPaymentStatus, $processableStatuses)) {
          $this->_logger->debug(
              ">>>>> PAYSTAND-FINISH: payment {$psPaymentStatus}, no need to update order"
          );
          $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
          $result->setData(
              ['success_message' => __("Event verified, payment {$psPaymentStatus}, no further action")]
          );
          return $result;
        }

        // Get quote id from request
        $quoteId = $json->resource->meta->quote;
        $this->_logger->debug('>>>>> PAYSTAND-QUOTE: magento 2 webhook identified with quote id = ' . $quoteId);
        $quoteIdMask = $this->_quoteIdMaskFactory->create()->load($quoteId, 'masked_id');
        // If the quoteId is not masked, it comes from a logged in user and should be used as is.
        $id = (empty($quoteIdMask->getQuoteId())) ? $json->resource->meta->quote : $quoteIdMask->getQuoteId();

        // Get Order Id from quote using repository (service contract)
        try {
            $quote = $this->cartRepository->get((int)$id);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            $this->_logger->error('>>>>> PAYSTAND-ERROR: Quote not found for ID: ' . $id);
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_BAD_REQUEST);
            $result->setData(['error_message' => __('Quote not found')]);
            return $result;
        } catch (\Magento\Framework\Exception\StateException $e) {
            $this->_logger->error('>>>>> PAYSTAND-ERROR: Quote in invalid state for ID: ' . $id . ' - ' . $e->getMessage());
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_BAD_REQUEST);
            $result->setData(['error_message' => __('Quote cannot be loaded')]);
            return $result;
        }

        $this->ignoredForeignOrder = null;
        $this->currentDeliveryPaymentId = $this->deliveredPaymentId($json);
        $this->recordPaymentOnQuote($quote, $json);

        $order = $this->waitForOrder($quote);

        // No owned order after the retries: create from the paid quote. createOrderFromQuote
        // refuses a payment older than a skipped foreign order on the same quote_id.
        if (!$this->orderExists($order)) {
            $order = $this->createOrderFromQuote($quote, $json);
        }

        // Server-side creation also failed (or was not possible).
        if (!$order || !$order->getId()) {
            // The payment failed, so another delivery cannot place an order.
            // Answer 200 when the sender is still waiting. This rescue runs
            // after the wait above. A sender that already timed out
            // does not see this answer, and its own retry cap still applies.
            if (!empty($this->lastRescueFailure['paymentFailed'])) {
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData(
                    ['success_message' => __('Payment failed at Paystand, no order created')]
                );
                return $result;
            }

            // Give up only when the failure is terminal AND the event has outlived
            // the window; a transient blip must still get its retries.
            if ($this->isRescueTerminalAndExpired($json)) {
                $reason = $this->lastRescueFailure['message'] ?? 'unknown';
                $this->_logger->error(
                    '>>>>> PAYSTAND-ABANDONED: Giving up on quote ' . $quote->getId()
                    . ' after ' . self::RESCUE_ABANDON_AFTER_HOURS . 'h; cart cannot be placed: ' . $reason
                );
                try {
                    $abandonMessage = 'Paid but unplaceable for >' . self::RESCUE_ABANDON_AFTER_HOURS
                        . 'h; needs manual resolution. Last error: ' . $reason;
                    if (!empty($this->lastRescueFailure['refused'])) {
                        $abandonMessage = 'captured_cart_refused: ' . $abandonMessage;
                    }
                    CloudLogger::ship(CloudLogger::EVENT_RESCUE_ABANDONED, [
                        'quote_id'      => (string)$quote->getId(),
                        'payment_id'    => $json->resource->id ?? '',
                        'error_message' => $abandonMessage,
                    ]);
                } catch (\Throwable $e) {
                    // CloudLogger failure — silently ignored to protect payment flow
                }
                // 200 stops redelivery. The payment stands with no order, so the
                // rescue_abandoned event above is what support works from.
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData([
                    'success_message' => __('Order cannot be created for this quote; abandoned after retry window')
                ]);
                return $result;
            }

            // Otherwise keep the existing behaviour: 404 so Paystand retries.
            $this->_logger->error('>>>>> PAYSTAND-ERROR: Order not found after retries for quote: ' . $quote->getId());
            try {
                CloudLogger::ship(CloudLogger::EVENT_WEBHOOK_NO_ORDER, [
                'quote_id'      => (string)$quote->getId(),
                'payment_id'    => $json->resource->id ?? '',
                'error_message' => 'Order not found after retries. Returning 404 for Paystand retry. Payment status: ' . $psPaymentStatus,
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored to protect payment flow
            }
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_NOT_FOUND);
            $result->setData(['error_message' => __('Order not found')]);
            return $result;
        }

        if ($order) {
            // Reload order to get latest state
            $order = $this->_orderRepository->get($order->getId());
            
            // Get current order statuses
            $state = $order->getState();
            $status = $order->getStatus();
            $this->_logger->debug(
                '>>>>> PAYSTAND-ORDER: current order id: "' . $order->getIncrementId()
                    . '", current order state: "' . $state . '", current order status: "' . $status . '"'
            );

            // Skip processing if order is canceled
            if ($state == Order::STATE_CANCELED) {
                $this->_logger->debug(
                    '>>>>> PAYSTAND-FINISH: Order is canceled, no further action needed'
                );
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData([
                    'success_message' => __('Order is canceled, no further action needed')
                ]);
                return $result;
            }

            // A hold stays in place, whether a merchant, a fraud check or the amount check set it,
            // and a complete or closed order is not reopened. A held order records the payment once.
            if (in_array($state, [Order::STATE_HOLDED, Order::STATE_COMPLETE, Order::STATE_CLOSED], true)) {
                $recorded = 'no';
                $wouldInvoice = $psPaymentStatus == $updateOrderOn
                    || $psPaymentStatus == 'paid' || $psPaymentStatus == 'posted';
                if ($state === Order::STATE_HOLDED && $wouldInvoice) {
                    $recorded = $this->recordPaymentOnHeldOrder($order, json_decode($body, true)['resource']);
                }
                $notOpen = 'order ' . $order->getIncrementId() . ' is ' . $state . ', payment '
                    . ($json->resource->id ?? '') . ' ' . $psPaymentStatus . ' not invoiced, recorded=' . $recorded;
                $this->_logger->warning('>>>>> PAYSTAND-ORDER-NOT-OPEN: ' . $notOpen);
                try {
                    CloudLogger::ship(CloudLogger::EVENT_WEBHOOK_ORDER_NOT_OPEN, [
                        'quote_id'      => (string)($order->getQuoteId() ?? ''),
                        'payment_id'    => $json->resource->id ?? '',
                        'error_message' => $notOpen,
                    ]);
                } catch (\Throwable $e) {
                    // CloudLogger failure — silently ignored to protect payment flow
                }
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData([
                    'success_message' => __('Order is %1, no further action needed', $state)
                ]);
                return $result;
            }

            // If order is in processing and payment status is paid/posted, check if we need to create invoice
            if ($state == Order::STATE_PROCESSING && ($psPaymentStatus == $updateOrderOn || $psPaymentStatus == 'paid' || $psPaymentStatus == 'posted')) {
                $this->_logger->debug(
                    '>>>>> PAYSTAND-PROCESSING: Order already in processing state, checking if invoice needs to be created for payment status: ' . $psPaymentStatus
                );
                
                // Check if invoice already exists
                $invoices = $this->_invoiceCollectionFactory->create()
                    ->addAttributeToFilter('order_id', ['eq' => $order->getId()]);
                
                if ((int)$invoices->count() > 0) {
                    $this->_logger->debug(
                        '>>>>> PAYSTAND-FINISH: Order already has invoice, no further action needed'
                    );
                    $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                    $result->setData([
                        'success_message' => __('Order already has invoice, no further action needed')
                    ]);
                    return $result;
                }
                
                // Invoice doesn't exist, create it
                $this->_logger->debug('>>>>> PAYSTAND-PROCESSING: Creating transaction and invoice for paid order...');
                $paymentResource = json_decode($body, true)['resource'];
                $this->createTransaction($order, $paymentResource);
                $outcome = $this->invoiceWhenAmountMatches($order, $paymentResource);

                $this->_logger->debug(
                    '>>>>> PAYSTAND-FINISH: Paystand payment status: "' . $psPaymentStatus
                        . '", order ' . $order->getIncrementId() . ' state: "' . $order->getState()
                        . '", outcome: ' . $outcome
                );
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData([
                    'success_message' => $this->invoiceOutcomeMessage($outcome)
                ]);
                return $result;
            }
            
            // If order is already in processing state but payment is not paid/posted yet, skip
            if ($state == Order::STATE_PROCESSING) {
                $this->_logger->debug(
                    '>>>>> PAYSTAND-FINISH: Order already in processing state, payment status is ' . $psPaymentStatus . ', no further action needed'
                );
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData([
                    'success_message' => __('Order already in processing, awaiting payment confirmation')
                ]);
                return $result;
            }

            // If we're here, order is in pending (or another non-final state) and needs to be processed
            $this->_logger->debug(
                ">>>>> PAYSTAND-PROCESSING: Order is in state '{$state}', payment status is '{$psPaymentStatus}', proceeding to update..."
            );

            $newStatus = $this->newOrderStatus($psPaymentStatus);

            if ($newStatus != '') {
                $this->_logger->debug(">>>>> PAYSTAND-PROCESSING: Changing order state from '{$state}' to '{$newStatus}'");
                
                $state = $newStatus;
                $status = $newStatus;

                // Assign new status to Magento 2 Order
                $order->setState($state);
                $order->setStatus($status);
                $order->save();
                
                $this->_logger->debug(">>>>> PAYSTAND-PROCESSING: Order state set to '{$newStatus}' and saved immediately. Order ID: " . $order->getIncrementId());
            } else {
                $this->_logger->debug(">>>>> PAYSTAND-PROCESSING: newOrderStatus() returned empty for payment status '{$psPaymentStatus}'");
            }

            // Only create transaction and invoice when the payment is on paid/posted status
            $outcome = null;
            if ($psPaymentStatus == $updateOrderOn) {
                $this->_logger->debug(">>>>> PAYSTAND-PROCESSING: Payment status matches configured updateOrderOn ('{$updateOrderOn}'), creating transaction and invoice...");
                $paymentResource = json_decode($body, true)['resource'];
                $this->createTransaction($order, $paymentResource);
                $outcome = $this->invoiceWhenAmountMatches($order, $paymentResource);
                $this->_logger->debug(">>>>> PAYSTAND-PROCESSING: Order " . $order->getIncrementId() . " invoice outcome: " . $outcome);
            } else {
                $this->_logger->debug(">>>>> PAYSTAND-PROCESSING: Payment status '{$psPaymentStatus}' does not match updateOrderOn '{$updateOrderOn}', skipping transaction/invoice creation");
            }

            // The amount check held the order or tried to. The gate already logged it.
            if ($outcome === PaymentAmountGate::OUTCOME_HELD || $outcome === PaymentAmountGate::OUTCOME_HOLD_FAILED) {
                $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
                $result->setData(['success_message' => $this->invoiceOutcomeMessage($outcome)]);
                return $result;
            }

            // Finish and send back success response
            $this->_logger->debug(
                '>>>>> PAYSTAND-FINISH: Paystand payment status: "' . $psPaymentStatus
                    . '", new order state: "' . $state
                    . '", new order status: "' . $status . '"'
            );
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Response::HTTP_OK);
            $result->setData(
                [
                    'success_message' => __('Event verified, order status changed'),
                    'order' => [
                        'newState' => __($state),
                        'newStatus' => __($status)
                    ]
                ]
            );
            try {
                CloudLogger::ship(CloudLogger::EVENT_WEBHOOK_ORDER_CREATED, [
                'quote_id'      => (string)($order->getQuoteId() ?? ''),
                'payment_id'    => $json->resource->id ?? '',
                'error_message' => 'order=' . $order->getIncrementId() . ' state=' . $state . ' status=' . $status,
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored to protect payment flow
            }
            return $result;
        } else {
            $this->_logger->error('>>>>> PAYSTAND-ERROR: Order not found after retries for quote: ' . $id);
            $result->setHttpResponseCode(\Magento\Framework\Webapi\Exception::HTTP_NOT_FOUND);
            $result->setData(['error_message' => __('Order not found')]);
            try {
                CloudLogger::ship(CloudLogger::EVENT_WEBHOOK_NO_ORDER, [
                'quote_id'      => (string)$id,
                'payment_id'    => $json->resource->id ?? '',
                'error_message' => 'Order not found in final else branch. Payment status: ' . $psPaymentStatus,
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored to protect payment flow
            }
            return $result;
        }
    }

    /**
     * Records a captured payment's id on the cart as soon as the event is verified. Checkout
     * does not open the payment widget for a cart with a payment id, so the shopper cannot
     * pay twice. An id that is already there is kept.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \stdClass $json
     */
    private function recordPaymentOnQuote($quote, $json): void
    {
        $paymentId = $this->deliveredPaymentId($json);
        $isCaptured = in_array($this->deliveredStatus($json), PaymentStatus::CAPTURED_STATUSES, true);
        if ($paymentId === '' || !$isCaptured) {
            return;
        }

        // Shared quote_id: do not stamp the prior customer's payment onto the new cart.
        $prior = $this->quoteAccess->newestOrderForQuoteId((int)$quote->getId());
        if ($prior
            && !$this->quoteAccess->orderBelongsToQuote($prior, $quote)
            && $this->quoteAccess->orderCarriesPaymentId($prior, $paymentId)
        ) {
            $this->_logger->warning(
                '>>>>> PAYSTAND-WEBHOOK: Skipping payment stamp on quote ' . $quote->getId()
                . ': payment ' . $paymentId . ' already belongs to order ' . $prior->getIncrementId()
            );
            return;
        }

        try {
            $resource = $quote->getResource();
            $recorded = $resource->getConnection()->update(
                $resource->getMainTable(),
                ['paystand_payment_id' => $paymentId],
                [
                    'entity_id = ?' => (int)$quote->getId(),
                    "paystand_payment_id IS NULL OR paystand_payment_id = ''",
                ]
            );
        } catch (\Throwable $e) {
            $this->_logger->error(
                '>>>>> PAYSTAND-WEBHOOK: Could not record payment ' . $paymentId . ' on quote '
                . $quote->getId() . ': ' . $e->getMessage()
            );
            return;
        }

        if ($recorded > 0) {
            $quote->setData('paystand_payment_id', $paymentId);
            $this->_logger->debug(
                '>>>>> PAYSTAND-WEBHOOK: Recorded payment ' . $paymentId . ' on quote ' . $quote->getId()
            );
        }
    }

    /** @param \stdClass $json */
    private function deliveredPaymentId($json): string
    {
        return (string)($json->resource->id ?? '');
    }

    /** @param \stdClass $json */
    private function deliveredStatus($json): string
    {
        return strtolower(trim((string)($json->resource->status ?? '')));
    }

    /**
     * Waits for checkout to place the order. An order that checkout already invoiced
     * needs no update, so it is returned at once.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @return \Magento\Sales\Model\Order|null
     */
    private function waitForOrder($quote)
    {
        $waited = 0;
        $order = $this->findOrder($quote);
        $seenAt = $this->orderExists($order) ? 0 : null;
        while ($waited < $this->orderWaitLimit($order, $seenAt)) {
            $this->pause(self::ORDER_POLL_SECONDS);
            $waited += self::ORDER_POLL_SECONDS;
            $order = $this->findOrder($quote);
            if ($seenAt === null && $this->orderExists($order)) {
                $seenAt = $waited;
            }
        }

        $this->_logger->debug(
            '>>>>> PAYSTAND-WEBHOOK: Order ' . ($this->orderExists($order) ? 'found' : 'not found')
            . ' after waiting ' . $waited . 's for quote ' . $quote->getId()
        );
        return $order;
    }

    /**
     * @param \Magento\Sales\Model\Order|null $order
     * @param int|null $seenAt Seconds into the wait when the order first appeared.
     */
    private function orderWaitLimit($order, ?int $seenAt): int
    {
        if (!$this->orderExists($order)) {
            return self::ORDER_WAIT_SECONDS;
        }
        if ($this->hasInvoice($order)) {
            return 0;
        }
        return max(self::FIRST_UPDATE_SECONDS, $seenAt + self::ORDER_SETTLE_SECONDS);
    }

    /** @param \Magento\Sales\Model\Order|null $order */
    private function orderExists($order): bool
    {
        return $order && $order->getId();
    }

    /**
     * Protected so unit tests can skip the wait.
     */
    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    private function buildCurl($curl, $verb, $body = "", $extheaders = null)
    {
        // Initialize default headers
        $headers = [
            "Content-Type" => "application/json",
            "Accept" => "application/json"
        ];
        // Add external headers for this particular request if any
        if (null != $extheaders) {
            $headers = array_merge($headers, $extheaders);
        }
        $curl->setHeaders($headers);

        // Initialize default options and set the body for this request
        $curlOptions = [
            CURLOPT_USERAGENT => "Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:32.0) Gecko/20100101 Firefox/32.0",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $verb,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_POSTFIELDS => $body
        ];
        $curl->setOptions($curlOptions);
        return $curl;
    }

    private function runCurl($curl, $url)
    {
        $curl->post($url, null);
        $raw_response = $curl->getBody();
        $response = json_decode($raw_response);
        return $response;
    }

    private function cleanObject($obj, $whitelist)
    {
        $ret = new stdClass;
        foreach ($whitelist as $prop) {
            $ret->$prop = $obj->$prop;
        }
        return $ret;
    }

    private function newOrderStatus($status)
    {
        $newStatus = '';
        if ($status == $this->updateOrderOn || $status == 'processing' || $status == 'posted' || $status == 'paid') {
            $newStatus = Order::STATE_PROCESSING;
        } else if ($status == 'canceled') {
            $newStatus = Order::STATE_CANCELED;
        }
        return $newStatus;
    }

    /**
     * Returns a Paystand OAuth access token. Protected so unit tests can stub it.
     */
    protected function getPaystandAccessToken()
    {
        $this->_logger->debug('>>>>> PAYSTAND-FETCH-ACCESS-TOKEN-START');
        return $this->paymentReader->accessToken();
    }

    /**
     * Verifies a webhook event with the Paystand API. Protected so unit tests can stub it.
     */
    protected function verifyPaystandEvent($access_token, $event)
    {
        $auth_header =
            [
                "Authorization" => "Bearer " . $access_token,
                "x-customer-id" => $this->scopeConfig->getValue(self::CUSTOMER_ID, self::STORE_SCOPE)
            ];
        $url = $this->paymentReader->baseUrl() . "/events/" . $event->id . "/verify";

        // Clean up json before sending for verification
        $attributeWhitelist = [
            "id", "object", "resource", "diff", "urls", "created", "lastUpdated", "status"
        ];
        $event = $this->cleanObject($event, $attributeWhitelist);

        $this->_logger->debug('>>>>> PAYSTAND-EVENT-VERIFICATION-START');
        $verificationCurl = $this->_objectManager->create(\Magento\Framework\HTTP\Client\Curl::class);
        $verificationCurl = $this->buildCurl($verificationCurl, "POST", json_encode($event), $auth_header);
        $response = $this->runCurl($verificationCurl, $url);
        if (null == $response || property_exists($response, "error")) {
            return false;
        } else {
            $this->_logger->debug('>>>>> PAYSTAND-EVENT-VERIFICATION-SUCCESS');
            return true;
        }
    }

    /**
     * Returns the payment's current status at Paystand, lowercased, or null when
     * it cannot be read.
     * Declared protected (not private) to allow PHPUnit partial mocking in unit tests.
     * See note on getPaystandAccessToken() for rationale.
     * NOTE: do not override this in production Magento extensions.
     *
     * @param string $paymentId
     * @return string|null
     */
    protected function fetchPaystandPaymentStatus(string $paymentId): ?string
    {
        $this->lastStatusReadReason = null;
        $read = $this->paymentReader->read($paymentId, (string)$this->paystandAccessToken);
        if (!$read->isFound()) {
            $this->logStatusReadFailure($paymentId, $read->failure());
            return null;
        }
        return $read->status();
    }

    /**
     * A status read that fails returns null, and the rescue then places the
     * order on the delivery status. The reason has to be in the log, or a
     * rejected token looks the same as a skipped check.
     */
    private function logStatusReadFailure(string $paymentId, string $reason): void
    {
        $this->lastStatusReadReason = $reason;
        $this->_logger->warning(
            '>>>>> PAYSTAND-WEBHOOK: Could not read payment ' . $paymentId . ' status: ' . $reason
        );
    }

    private function createTransaction($order = null, $paymentData = [])
    {
        try {
            //get payment object from order object
            $this->_logger->debug('>>>>> PAYSTAND-CREATE-TRANSACTION-START');
            $payment = $order->getPayment();
            $payment->setLastTransId($paymentData['id']);
            $payment->setTransactionId($paymentData['id']);
            $payment->setAdditionalInformation(
                [\Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS => $paymentData]
            );

            $charged = $this->amountGate->displayAmount($paymentData, $order->getGrandTotal());
            $chargedCurrency = strtoupper(trim((string)($paymentData['currency'] ?? $order->getOrderCurrencyCode())));
            $formatedPrice = trim($chargedCurrency . ' ' . number_format($charged, 2, '.', ''));

            $paystandPaymentInfo = $this->retrievePaystandPaymentInfo($paymentData);
            $message = sprintf(
                'Amount: %s<br/>Paystand Payment ID: %s<br/>Paystand Payer ID: %s<br/>'
                    .'Paystand %s ID: %s<br/>Magento quote ID: %s<br/>',
                $formatedPrice,
                $paystandPaymentInfo['paystandTransactionId'],
                $paystandPaymentInfo['payerId'],
                $paystandPaymentInfo['sourceType'],
                $paystandPaymentInfo['sourceId'],
                $paystandPaymentInfo['quote']
            );
            //get the object of builder class
            $trans = $this->_builderInterface;
            $transaction = $trans->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($paymentData['id'])
                ->setAdditionalInformation(
                    [\Magento\Sales\Model\Order\Payment\Transaction::RAW_DETAILS
                        => $paystandPaymentInfo]
                )
                ->setFailSafe(true)
                //build method creates the transaction and returns the object
                ->build(\Magento\Sales\Model\Order\Payment\Transaction::TYPE_CAPTURE);

            $payment->addTransactionCommentsToOrder(
                $transaction,
                $message
            );
            $payment->setParentTransactionId(null);
            $payment->save();
            $order->save();

            $transactionId = $transaction->save()->getTransactionId();
            $this->_logger->debug('>>>>> PAYSTAND-CREATE-TRANSACTION-FINISH: transactionId: ' . $transactionId);
            return  $transactionId;
        } catch (\Magento\Framework\Exception\AlreadyExistsException $e) {
            $this->_logger->debug('>>>>> PAYSTAND-EXCEPTION: ' . $e);
        }
    }

    private function retrievePaystandPaymentInfo($json)
    {
        if ($json) {
            $paymentInfo = [
                'paystandTransactionId' => $json['id'],
                'amount' => $json['settlementAmount'],
                'currency' => $json['settlementCurrency'],
                'paymentStatus' => $json['status'],
                'payerId' => $json['payerId'],
                'sourceType' => $json['sourceType'],
                'sourceId' => $json['sourceId'],
                'quote' => $json['meta']['quote']
            ];
        } else {
            $paymentInfo = [];
        }
        return $paymentInfo;
    }

    /**
     * Invoice only when Paystand's amount matches the order total. Otherwise hold.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param array<string, mixed> $paymentData
     * @return string self::INVOICED, self::NOT_INVOICEABLE, or a PaymentAmountGate hold outcome
     */
    private function invoiceWhenAmountMatches($order, array $paymentData): string
    {
        // An invoiced order skips the check.
        if ($this->hasInvoice($order)) {
            return self::INVOICED;
        }

        $outcome = $this->amountGate->checkOrder($order, $paymentData);
        if ($outcome !== PaymentAmountGate::OUTCOME_INVOICE) {
            return $outcome;
        }

        return $this->createInvoice($order) ? self::INVOICED : self::NOT_INVOICEABLE;
    }

    private function invoiceOutcomeMessage(string $outcome)
    {
        switch ($outcome) {
            case self::INVOICED:
                return __('Invoice created for order');
            case PaymentAmountGate::OUTCOME_HELD:
                return __('Paystand amount not confirmed against the order total, order held and not invoiced');
            case PaymentAmountGate::OUTCOME_HOLD_FAILED:
                return __('Paystand amount not confirmed against the order total, order not invoiced, hold not saved');
            default:
                return __('Order cannot be invoiced, no invoice created');
        }
    }

    /**
     * Records the payment and the amount check on an order that is already on hold,
     * once per payment. The hold stays, so the merchant decides when to invoice.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param array<string, mixed> $paymentData
     * @return string what was done, for the log
     */
    private function recordPaymentOnHeldOrder($order, array $paymentData): string
    {
        $paymentId = (string)($paymentData['id'] ?? '');
        $payment = $order->getPayment();
        if ($paymentId === '' || !$payment) {
            return 'no_payment';
        }
        // createTransaction() sets this, so the amount check has already run for this payment.
        if ((string)$payment->getLastTransId() === $paymentId) {
            return 'already';
        }
        if ($this->hasInvoice($order)) {
            return self::INVOICED;
        }

        $this->createTransaction($order, $paymentData);
        $outcome = $this->amountGate->checkOrder($order, $paymentData);
        if ($outcome === PaymentAmountGate::OUTCOME_INVOICE) {
            try {
                $order->addCommentToStatusHistory(
                    __('Paystand payment %1 matches the order total. The order was on hold, so it was not invoiced.', $paymentId),
                    false
                );
                $order->save();
            } catch (\Throwable $e) {
                $this->_logger->error(
                    '>>>>> PAYSTAND-ORDER-NOT-OPEN: comment not saved on order ' . $order->getIncrementId() . ': ' . $e->getMessage()
                );
            }
        }
        return $outcome;
    }

    /** @param \Magento\Sales\Model\Order $order */
    private function hasInvoice($order): bool
    {
        $invoices = $this->_invoiceCollectionFactory->create()
            ->addAttributeToFilter('order_id', ['eq' => $order->getId()]);
        return (int)$invoices->count() > 0;
    }

    private function createInvoice($order)
    {
        try {
            $this->_logger->debug('>>>>> PAYSTAND-CREATE-INVOICE-START');
            if ($order) {
                $invoices = $this->_invoiceCollectionFactory->create()
                    ->addAttributeToFilter('order_id', ['eq' => $order->getId()]);

                $invoices->getSelect()->limit(1);

                if ((int)$invoices->count() !== 0) {
                    $invoices = $invoices->getFirstItem();
                    $invoice = $this->_invoiceRepository->get($invoices->getId());
                    return $invoice;
                }

                if (!$order->canInvoice()) {
                    return null;
                }

                $invoice = $this->_invoiceService->prepareInvoice($order);
                $invoice->setRequestedCaptureCase(\Magento\Sales\Model\Order\Invoice::CAPTURE_ONLINE);
                $invoice->register();
                $invoice->getOrder()->setCustomerNoteNotify(false);
                $invoice->getOrder()->setIsInProcess(true);
                $order->addStatusHistoryComment(__('Automatically INVOICED by Paystand'), false);
                $transactionSave = $this->_transactionFactory
                    ->create()
                    ->addObject($invoice)
                    ->addObject($invoice->getOrder());
                $transactionSave->save();
                $this->_logger->debug('>>>>> PAYSTAND-CREATE-INVOICE-FINISH: invoiceId: ' . $invoice->getEntityId());
                return $invoice;
            }
        } catch (\Exception $e) {
            throw new \Magento\Framework\Exception\LocalizedException(
                __($e->getMessage())
            );
        }
    }


    /**
     * Comprehensive method to find an order using multiple approaches
     * 
     * @param \Magento\Quote\Model\Quote $quote
     * @return \Magento\Sales\Model\Order|null
     */
    protected function findOrder($quote)
    {
        $quoteId = $quote->getId();
        $reservedOrderId = $quote->getReservedOrderId();
        $this->_logger->debug(">>>>> PAYSTAND-WEBHOOK: Finding order for Quote ID: {$quoteId}, Reserved Order ID: {$reservedOrderId}");

        // Method 1: Try to load by increment ID
        try {
            $order = $this->_objectManager->create(\Magento\Sales\Model\Order::class)
                ->loadByIncrementId($reservedOrderId);

            if ($this->acceptFoundOrder($order, $quote, 'increment ID')) {
                return $order;
            }
        } catch (\Exception $e) {
            $this->_logger->debug(">>>>> PAYSTAND-WEBHOOK: Error loading order by increment ID: " . $e->getMessage());
        }

        // Method 2: Try to load by entity ID if the reserved ID is numeric
        if (is_numeric($reservedOrderId)) {
            try {
                $order = $this->_objectManager->create(\Magento\Sales\Model\Order::class)
                    ->load($reservedOrderId);

                // A numeric reserved id can match an unrelated entity_id. Require the
                // same quote id as well as ownership.
                if ($order && $order->getId()
                    && (int)$order->getQuoteId() === (int)$quoteId
                    && $this->acceptFoundOrder($order, $quote, 'entity ID')
                ) {
                    return $order;
                }
            } catch (\Exception $e) {
                $this->_logger->debug(">>>>> PAYSTAND-WEBHOOK: Error loading order by entity ID: " . $e->getMessage());
            }
        }

        // Method 3: Try to find by quote ID
        try {
            $orderCollection = $this->_objectManager->create(\Magento\Sales\Model\ResourceModel\Order\Collection::class)
                ->addFieldToFilter('quote_id', $quoteId)
                ->setOrder('entity_id', 'DESC')
                ->setPageSize(1);

            if ($orderCollection->getSize() > 0) {
                $order = $orderCollection->getFirstItem();
                if ($this->acceptFoundOrder($order, $quote, 'quote ID')) {
                    return $order;
                }
            }
        } catch (\Exception $e) {
            $this->_logger->debug(">>>>> PAYSTAND-WEBHOOK: Error finding order by quote ID: " . $e->getMessage());
        }

        // Method 4: Direct database query as last resort
        try {
            $connection = $this->_objectManager->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
            $tableName = $connection->getTableName('sales_order');

            // Query by quote_id
            $select = $connection->select()
                ->from($tableName)
                ->where('quote_id = ?', $quoteId)
                ->order('entity_id DESC')
                ->limit(1);

            $orderData = $connection->fetchRow($select);

            if ($orderData && isset($orderData['entity_id'])) {
                $order = $this->_objectManager->create(\Magento\Sales\Model\Order::class)
                    ->load($orderData['entity_id']);

                if ($this->acceptFoundOrder($order, $quote, 'direct database query')) {
                    return $order;
                }
            }
        } catch (\Exception $e) {
            $this->_logger->debug(">>>>> PAYSTAND-WEBHOOK: Error with direct database query: " . $e->getMessage());
        }

        $this->_logger->debug(">>>>> PAYSTAND-WEBHOOK: Could not find any order for Quote ID: {$quoteId}");
        return null;
    }

    /**
     * Record why rescue must not place on a shared quote_id and return null.
     *
     * @return null
     */
    private function refuseForeignRescue(int $quoteId)
    {
        $this->lastRescueFailure = [
            'terminal' => true,
            'message'  => 'payment predates a foreign order on shared quote_id',
        ];
        $this->_logger->warning(
            '>>>>> PAYSTAND-WEBHOOK: Refusing createOrderFromQuote for quote ' . $quoteId
            . ': payment predates foreign order ' . $this->ignoredForeignOrder->getIncrementId()
        );
        return null;
    }

    /**
     * True when the delivered payment was created after the order. A missing or
     * unreadable date counts as not after, so rescue stays refused.
     *
     * @param \stdClass $json
     */
    private function paymentPostdatesOrder($json, Order $order): bool
    {
        $paymentCreated = strtotime((string)($json->resource->created ?? ''));
        $orderCreated = strtotime((string)$order->getCreatedAt());
        return $paymentCreated > 0 && $orderCreated > 0 && $paymentCreated > $orderCreated;
    }

    /**
     * Keep an order only when it belongs to this cart. A shared quote id can
     * point at another customer's order.
     *
     * @param \Magento\Sales\Model\Order|null $order
     * @param \Magento\Quote\Model\Quote $quote
     * @param string $via Lookup method name for the debug log
     * @return bool
     */
    private function acceptFoundOrder($order, $quote, string $via): bool
    {
        if (!$order || !$order->getId()) {
            return false;
        }

        if ($this->quoteAccess->orderBelongsToQuote($order, $quote)) {
            $this->_logger->debug(
                '>>>>> PAYSTAND-WEBHOOK: Found order by ' . $via . ': ' . $order->getIncrementId()
            );
            return true;
        }

        // Shared quote_id: Magento reused the cart. A retry for the prior payment must
        // still update that prior order — never look like "no order" and rescue-place.
        if ($this->quoteAccess->orderCarriesPaymentId($order, $this->currentDeliveryPaymentId)) {
            $this->quoteAccess->reportForeignOrder($quote, $order, 'webhook ' . $via . ' prior payment');
            $this->_logger->warning(
                '>>>>> PAYSTAND-WEBHOOK: Attaching delivery to prior order on shared quote via '
                . $via . ': ' . $order->getIncrementId()
            );
            return true;
        }

        $this->ignoredForeignOrder = $order;
        $this->quoteAccess->reportForeignOrder($quote, $order, 'webhook ' . $via);
        return false;
    }

    /**
     * Create an order server-side from a paid-but-unconverted quote, so a captured
     * payment always yields one. Any failure returns null, and lastRescueFailure
     * tells the caller whether a redelivery can help.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \stdClass $json
     * @return \Magento\Sales\Model\Order|null
     */
    protected function createOrderFromQuote($quote, $json)
    {
        $quoteId = $quote ? (int)$quote->getId() : 0;
        if ($quoteId <= 0) {
            return null;
        }

        if ($this->ignoredForeignOrder && !$this->paymentPostdatesOrder($json, $this->ignoredForeignOrder)) {
            return $this->refuseForeignRescue($quoteId);
        }

        // Only a status that newOrderStatus() maps to STATE_PROCESSING creates an order. The
        // empty check matters: newOrderStatus() compares loosely, and '' == null in PHP.
        $psPaymentStatus = $json->resource->status ?? null;
        if (!$psPaymentStatus || $this->newOrderStatus($psPaymentStatus) !== Order::STATE_PROCESSING) {
            $this->_logger->debug(
                '>>>>> PAYSTAND-WEBHOOK: Not creating order server-side for quote ' . $quoteId
                . ' — payment status "' . (string)$psPaymentStatus . '" does not advance an order'
            );
            return null;
        }

        // The lock stops a second webhook from placing a second order. The browser's placeOrder
        // does not take it, so the quote's is_active flag is checked again inside the lock.
        $lockName = 'paystand_place_order_' . $quoteId;
        $lockAcquired = false;
        try {
            $lockAcquired = $this->lockManager->lock($lockName, 5);
        } catch (\Throwable $e) {
            $this->_logger->error('>>>>> PAYSTAND-WEBHOOK: Lock acquisition failed for ' . $lockName . ': ' . $e->getMessage());
        }
        if (!$lockAcquired) {
            // Fall back to search only. The log makes lock contention visible.
            $this->_logger->warning('>>>>> PAYSTAND-WEBHOOK: Could not acquire place-order lock for quote ' . $quoteId . '; using existing order if any');
            try {
                CloudLogger::ship(CloudLogger::EVENT_PLACEORDER_LOCK_FALLBACK, [
                    'quote_id'      => (string)$quoteId,
                    'payment_id'    => $json->resource->id ?? '',
                    'error_message' => 'Place-order lock not acquired; server-side creation skipped this delivery',
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored
            }
            return $this->findOrder($quote);
        }

        // Whether we reactivated the quote, so the failure path can undo it.
        $reactivated = false;
        // After placeOrder commits, the in-memory quote is stale, so the rollback is skipped.
        $placed = false;

        try {
            // Check again in case the browser's placeOrder just succeeded.
            $existing = $this->findOrder($quote);
            if ($existing && $existing->getId()) {
                return $existing;
            }

            if ($this->paymentFailedSinceDelivery($json, $quoteId)) {
                // The browser can place the order during the read. Do not clear
                // the quote out from under that order.
                $placedDuringRead = $this->findOrder($quote);
                if ($placedDuringRead && $placedDuringRead->getId()) {
                    $this->shipRescue(
                        CloudLogger::EVENT_RESCUE_FAILED_ORDER_EXISTS,
                        $quoteId,
                        (string)($json->resource->id ?? ''),
                        'order=' . $placedDuringRead->getIncrementId() . ' exists; quote not cleared'
                    );
                    return $placedDuringRead;
                }
                // savepaymentdata records the id before this read. Leaving it
                // makes the next checkout say the cart is already paid.
                $this->releaseFailedPayment($quote, $quoteId, (string)($json->resource->id ?? ''));
                return null;
            }

            // The status read can take 5 seconds. The browser can place the
            // order during that time, after the check above.
            $existing = $this->findOrder($quote);
            if ($existing && $existing->getId()) {
                return $existing;
            }

            // QuoteRepository returns the copy loaded before the wait. findOrder() and the
            // capture-status re-read below read the database instead.
            try {
                $quote = $this->cartRepository->get($quoteId);
            } catch (\Exception $e) {
                $this->_logger->error('>>>>> PAYSTAND-WEBHOOK: Could not reload quote ' . $quoteId . ': ' . $e->getMessage());
                return null;
            }

            // An inactive quote may be converted, merged, expired or held. Only one with no order
            // is reactivated; placeOrder loads the quote through getActive().
            if (!$quote->getIsActive()) {
                $existing = $this->findOrder($quote);
                if ($existing && $existing->getId()) {
                    $this->_logger->debug('>>>>> PAYSTAND-WEBHOOK: Quote ' . $quoteId . ' already converted; using existing order ' . $existing->getIncrementId());
                    return $existing;
                }
                // ?: so an empty marker falls through to the webhook's id.
                $paymentEvidence = $quote->getData('paystand_payment_id') ?: ($json->resource->id ?? null);
                if (!$paymentEvidence) {
                    $this->_logger->debug('>>>>> PAYSTAND-WEBHOOK: Quote ' . $quoteId . ' inactive, never converted, and no payment evidence; not reactivating');
                    return null;
                }
                $this->_logger->warning('>>>>> PAYSTAND-WEBHOOK: Quote ' . $quoteId . ' inactive but never converted despite a successful payment; reactivating to rescue the paid cart');
                $quote->setIsActive(true);
                $reactivated = true;
            }

            // Nothing to place: an empty cart.
            if (!$quote->getItemsCount()) {
                $this->_logger->error('>>>>> PAYSTAND-WEBHOOK: Cannot create order server-side — quote empty. Quote ID: ' . $quoteId);
                return null;
            }

            // A quote abandoned before the client-side placeOrder may not have a
            // payment method assigned; placeOrder requires one.
            $payment = $quote->getPayment();
            if ($payment && !$payment->getMethod()) {
                $payment->setMethod(\PayStand\PayStandMagento\Model\Directpost::METHOD_CODE);
            }

            // With no email, stop and log why. placeOrder would throw a generic error.
            $email = $this->resolveQuoteCustomerEmail($quote);
            if (!$email) {
                $this->_logger->error('>>>>> PAYSTAND-WEBHOOK: Cannot create order server-side — no customer email on quote ' . $quoteId);
                try {
                    CloudLogger::ship(CloudLogger::EVENT_PLACEORDER_EXCEPTION, [
                        'quote_id'      => (string)$quoteId,
                        'payment_id'    => $json->resource->id ?? '',
                        'error_message' => 'Server-side order creation skipped: no customer email on quote',
                    ]);
                } catch (\Throwable $e) {
                    // CloudLogger failure — silently ignored
                }
                return null;
            }
            $quote->setCustomerEmail($email);

            // placeOrder reloads the quote and collects totals. The markers and snapshot let
            // CapturedQuoteTotals pin the paid totals and CapturedQuoteSubmit refuse a changed cart.
            $captureId = $quote->getData('paystand_payment_id') ?: ($json->resource->id ?? null);
            $captureStatus = strtolower(trim((string)$psPaymentStatus));
            if ($captureId && in_array($captureStatus, PaymentStatus::PLACE_ORDER_STATUSES, true)) {
                // The browser can record a stronger status during the wait, so the row's status counts.
                $captureStatus = PaymentStatus::keepStrongerStatus(
                    PaymentStatus::keepStrongerStatus(
                        (string)$quote->getData('paystand_capture_status'),
                        $this->persistedCaptureStatus($quote, $quoteId)
                    ),
                    $captureStatus
                );
                $quote->setData('paystand_payment_id', $captureId);
                $quote->setData('paystand_capture_status', $captureStatus);
                $this->_logger->debug(
                    '>>>>> PAYSTAND-WEBHOOK: Recorded capture markers on quote ' . $quoteId
                    . ' status=' . $captureStatus . ' before server-side placeOrder'
                );
            } else {
                $this->preserveCaptureStatus($quote, $quoteId);
            }

            try {
                CloudLogger::ship(CloudLogger::EVENT_QUOTE_SHIPPING_STATE, [
                    'quote_id'      => (string)$quoteId,
                    'payment_id'    => $json->resource->id ?? '',
                    'error_message' => 'createOrderFromQuote pre-place ' . $this->quoteShipping->describe($quote),
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored to protect payment flow
            }

            // Checkout can restamp the cart during the wait. Use the row's snapshot, and do not
            // save this copy's older one over it.
            $this->captureSnapshot->adoptPersistedSnapshot($quote);

            // Copy the paid amounts before the recollect rewrites grand_total. Marked as
            // rescue-stamped, since this cart is not proven to be the one paid for.
            $this->captureSnapshot->copyPaidRecollectAndStamp(
                $quote,
                'webhook-createorder',
                CaptureSnapshot::SOURCE_RESCUE
            );

            $this->cartRepository->save($quote);

            $orderId = $this->cartManagement->placeOrder($quoteId);
            $placed = true;
            $order = $this->_orderRepository->get($orderId);

            $this->_logger->debug('>>>>> PAYSTAND-WEBHOOK: Created order server-side from quote ' . $quoteId . ': ' . $order->getIncrementId());
            try {
                CloudLogger::ship(CloudLogger::EVENT_WEBHOOK_ORDER_CREATED, [
                    'quote_id'      => (string)$quoteId,
                    'payment_id'    => $json->resource->id ?? '',
                    'error_message' => 'order=' . $order->getIncrementId() . ' created server-side (source-of-truth fallback)',
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored to protect payment flow
            }

            return $order;
        } catch (\Throwable $e) {
            // LocalizedException = Magento rejecting the cart (shipping, address, stock,
            // minimum). Anything else is infrastructure and worth retrying.
            $this->lastRescueFailure = [
                'terminal' => $e instanceof \Magento\Framework\Exception\LocalizedException,
                'refused'  => $e instanceof CapturedCartChangedException,
                'message'  => $e->getMessage(),
            ];
            $this->_logger->error('>>>>> PAYSTAND-ERROR: Server-side order creation failed for quote ' . $quoteId . ': ' . $e->getMessage());

            // Undo a reactivation when placement failed, but not after placeOrder committed.
            if ($reactivated && !$placed) {
                try {
                    $quote->setIsActive(false);
                    $this->cartRepository->save($quote);
                    $this->_logger->debug('>>>>> PAYSTAND-WEBHOOK: Rolled back reactivation of quote ' . $quoteId);
                } catch (\Throwable $rollbackError) {
                    $this->_logger->error('>>>>> PAYSTAND-ERROR: Failed to roll back reactivation of quote ' . $quoteId . ': ' . $rollbackError->getMessage());
                }
            }

            try {
                $errorMessage = 'Server-side placeOrder failed: ' . $e->getMessage();
                if ($e instanceof CapturedCartChangedException) {
                    $errorMessage = 'captured_cart_refused: ' . $errorMessage;
                }
                CloudLogger::ship(CloudLogger::EVENT_PLACEORDER_EXCEPTION, [
                    'quote_id'      => (string)$quoteId,
                    'payment_id'    => $json->resource->id ?? '',
                    'error_message' => $errorMessage,
                ]);
            } catch (\Throwable $inner) {
                // CloudLogger failure — silently ignored
            }
            return null;
        } finally {
            try {
                $this->lockManager->unlock($lockName);
            } catch (\Throwable $e) {
                // The lock also ends with the DB session. Logged so a leaking lock is visible.
                $this->_logger->error('>>>>> PAYSTAND-WEBHOOK: Failed to release place-order lock ' . $lockName . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * A card can fail seconds after its processing delivery, and this delivery has
     * waited for the browser since then, so Paystand's current status decides.
     * When that status cannot be read, the order is placed on the delivery's own
     * status, as before, so a bank payment still in processing gets its order.
     *
     * @param \stdClass $json
     * @param int|string $quoteId
     * @return bool true when Paystand now reports the payment failed or canceled
     */
    private function paymentFailedSinceDelivery($json, $quoteId): bool
    {
        $deliveryStatus = strtolower(trim((string)($json->resource->status ?? '')));
        if (in_array($deliveryStatus, PaymentStatus::CAPTURED_STATUSES, true)) {
            return false;
        }

        $paymentId = (string)($json->resource->id ?? '');
        try {
            $currentStatus = $this->fetchPaystandPaymentStatus($paymentId);
        } catch (\Throwable $e) {
            $currentStatus = null;
        }

        if ($currentStatus === null) {
            $reason = $this->lastStatusReadReason ?: 'unknown';
            $this->_logger->warning(
                '>>>>> PAYSTAND-WEBHOOK: Could not read the current status of payment ' . $paymentId
                . ' for quote ' . $quoteId . ' (' . $reason . '); placing on delivery status ' . $deliveryStatus
            );
            try {
                CloudLogger::ship(CloudLogger::EVENT_RESCUE_STATUS_UNVERIFIED, [
                    'quote_id'      => (string)$quoteId,
                    'payment_id'    => $paymentId,
                    'error_message' => 'Current payment status not read (' . $reason . '); placing on delivery status ' . $deliveryStatus,
                ]);
            } catch (\Throwable $e) {
                // CloudLogger failure — silently ignored
            }
            return false;
        }

        if (!in_array($currentStatus, PaymentStatus::FAILED_STATUSES, true)) {
            return false;
        }

        $message = 'Delivery status ' . $deliveryStatus . ', Paystand now reports ' . $currentStatus;
        $this->lastRescueFailure = [
            'terminal'      => false,
            'refused'       => false,
            'paymentFailed' => true,
            'message'       => $message,
        ];
        $this->_logger->warning('>>>>> PAYSTAND-WEBHOOK: Not creating order for quote ' . $quoteId . ': ' . $message);
        return true;
    }

    /**
     * Drop this failed payment off the quote so the shopper can pay again.
     * The row is updated only when it still holds this payment id and the
     * capture status is empty or processing. A paid or posted status is left
     * alone: that row can hold a later payment's markers under the first id.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param int|string $quoteId
     * @param string $paymentId
     * @return void
     */
    private function releaseFailedPayment($quote, $quoteId, string $paymentId): void
    {
        if ($paymentId === '' || !$quote) {
            $this->shipRescue(
                CloudLogger::EVENT_RESCUE_PAYMENT_FAILED,
                $quoteId,
                $paymentId,
                'release=error missing payment id or quote'
            );
            return;
        }

        $statusGuard = "paystand_capture_status IS NULL OR paystand_capture_status IN ('', 'processing')";

        try {
            $resource = $quote->getResource();
            $connection = $resource->getConnection();
            $row = $connection->fetchRow(
                $connection->select()
                    ->from($resource->getMainTable(), ['paystand_payment_id', 'paystand_capture_status'])
                    ->where('entity_id = ?', $quoteId)
            );
            $storedId = is_array($row) ? (string)($row['paystand_payment_id'] ?? '') : '';
            $storedStatus = is_array($row)
                ? strtolower(trim((string)($row['paystand_capture_status'] ?? '')))
                : '';

            if ($storedId !== $paymentId) {
                $this->recordRelease($quoteId, $paymentId, 'not_matched', 'stored=' . $storedId);
                return;
            }
            if ($storedStatus === 'paid' || $storedStatus === 'posted') {
                $this->recordRelease($quoteId, $paymentId, 'skipped_captured', 'status=' . $storedStatus);
                return;
            }

            $cleared = $connection->update(
                $resource->getMainTable(),
                [
                    'paystand_payment_id' => null,
                    'paystand_capture_status' => null,
                    CaptureSnapshot::QUOTE_FIELD => null,
                ],
                [
                    'entity_id = ?' => $quoteId,
                    'paystand_payment_id = ?' => $paymentId,
                    $statusGuard,
                ]
            );
        } catch (\Throwable $e) {
            $this->_logger->error(
                '>>>>> PAYSTAND-WEBHOOK: Could not clear failed payment ' . $paymentId
                . ' from quote ' . $quoteId . ': ' . $e->getMessage()
            );
            $this->shipRescue(
                CloudLogger::EVENT_RESCUE_PAYMENT_FAILED,
                $quoteId,
                $paymentId,
                'release=error ' . $e->getMessage()
            );
            return;
        }

        if ((int)$cleared < 1) {
            $this->recordRelease($quoteId, $paymentId, 'not_matched', 'update matched no row');
            return;
        }

        try {
            if ((string)$quote->getData('paystand_payment_id') === $paymentId) {
                $quote->setData('paystand_payment_id', null);
                $quote->setData('paystand_capture_status', null);
                $quote->setData(CaptureSnapshot::QUOTE_FIELD, null);
            }
        } catch (\Throwable $e) {
            // The row is already clear. This copy is the one loaded before the wait.
        }

        $this->recordRelease($quoteId, $paymentId, 'cleared', '');
    }

    /**
     * @param int|string $quoteId
     */
    private function recordRelease($quoteId, string $paymentId, string $outcome, string $detail): void
    {
        $message = 'release=' . $outcome . ' payment=' . $paymentId;
        if ($detail !== '') {
            $message .= ' ' . $detail;
        }
        if ($outcome === 'cleared' && is_array($this->lastRescueFailure)) {
            $this->lastRescueFailure['message'] .= '; cleared the payment id from the quote';
        }
        if ($outcome === 'skipped_captured') {
            $this->_logger->warning(
                '>>>>> PAYSTAND-WEBHOOK: Did not clear quote ' . $quoteId . ': ' . $message
            );
        } else {
            $this->_logger->warning(
                '>>>>> PAYSTAND-WEBHOOK: Failed-payment release for quote ' . $quoteId . ': ' . $message
            );
        }
        $this->shipRescue(CloudLogger::EVENT_RESCUE_PAYMENT_FAILED, $quoteId, $paymentId, $message);
    }

    /**
     * @param int|string $quoteId
     */
    private function shipRescue(string $event, $quoteId, string $paymentId, string $message): void
    {
        try {
            CloudLogger::ship($event, [
                'quote_id'      => (string)$quoteId,
                'payment_id'    => $paymentId,
                'error_message' => $message,
            ]);
        } catch (\Throwable $e) {
            // CloudLogger failure — silently ignored
        }
    }

    /**
     * Copies a capture status recorded since load onto this copy, so saving it keeps it.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param int|string $quoteId
     * @return void
     */
    protected function preserveCaptureStatus($quote, $quoteId)
    {
        if (!empty($quote->getData('paystand_capture_status'))) {
            return;
        }

        $persisted = $this->persistedCaptureStatus($quote, $quoteId);
        if ($persisted !== '') {
            $quote->setData('paystand_capture_status', $persisted);
            $this->_logger->debug(
                '>>>>> PAYSTAND-WEBHOOK: Kept capture status ' . $persisted
                . ' recorded for quote ' . $quoteId . ' since it was loaded'
            );
        }
    }

    /**
     * paystand_capture_status as the quote row holds it now, '' when it holds none.
     *
     * @param mixed $quote
     * @param int $quoteId
     */
    private function persistedCaptureStatus($quote, $quoteId): string
    {
        try {
            // Uses the quote's own connection, so no extra dependency is needed.
            $resource = $quote->getResource();
            $connection = $resource->getConnection();
            $select = $connection->select()
                ->from($resource->getMainTable(), 'paystand_capture_status')
                ->where('entity_id = ?', $quoteId);
            return strtolower(trim((string)$connection->fetchOne($select)));
        } catch (\Throwable $e) {
            // A failed read must not stop the rescue; the worst case is the status
            // this delivery already held being saved as it was loaded.
            $this->_logger->error('>>>>> PAYSTAND-WEBHOOK: Could not re-read capture status: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * True when the last failure was terminal and the event is past the retry window.
     * An unusable timestamp never abandons.
     *
     * @param \stdClass $json
     */
    protected function isRescueTerminalAndExpired($json): bool
    {
        if (empty($this->lastRescueFailure['terminal'])) {
            return false;
        }

        // Fixed across redeliveries, so it measures how long this has been failing.
        $created = $json->created ?? null;
        if (!$created) {
            return false;
        }

        try {
            $createdAt = new \DateTimeImmutable((string)$created);
            $now = new \DateTimeImmutable('now');
        } catch (\Exception $e) {
            return false;
        }

        $ageHours = ($now->getTimestamp() - $createdAt->getTimestamp()) / 3600;

        return $ageHours > self::RESCUE_ABANDON_AFTER_HOURS;
    }

    /**
     * Finds an email for a quote that has none, from the billing or shipping address.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @return string|null
     */
    protected function resolveQuoteCustomerEmail($quote)
    {
        $email = $this->quoteAccess->resolveQuoteCustomerEmail($quote);
        return $email !== '' ? $email : null;
    }
}

<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Helper;

use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Model\Order\Invoice;
use PayStand\PayStandMagento\Model\PreauthTotals;

/**
 * Writes the Paystand hold onto the quote and copies it onto the order.
 * The hold is not a payment id.
 */
class PreauthStore
{
    private const CART_TOTAL = 'paystand_preauth_cart_total';
    private const CURRENCY = 'paystand_preauth_currency';

    private const COLUMNS = [
        'paystand_preauth_id',
        'paystand_preauth_status',
        'paystand_preauth_amount',
        'paystand_preauth_amount_captured',
        'paystand_preauth_amount_remaining',
        self::CURRENCY,
        'paystand_preauth_expires_at',
        self::CART_TOTAL
    ];

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var PreauthTotals
     */
    private $totals;

    public function __construct(ResourceConnection $resource, PreauthTotals $totals)
    {
        $this->resource = $resource;
        $this->totals = $totals;
    }

    public function isHoldOnly($entity): bool
    {
        $preauthId = trim((string) $entity->getData('paystand_preauth_id'));
        $paymentId = trim((string) $entity->getData('paystand_payment_id'));

        return $preauthId !== '' && $paymentId === '';
    }

    /**
     * The stored hold of an order in the shape PreauthCaptureGuard reads.
     *
     * @param \Magento\Sales\Model\Order $order
     */
    public function captureHold($order): array
    {
        return [
            'status' => $order->getData('paystand_preauth_status'),
            'remaining' => $order->getData('paystand_preauth_amount_remaining'),
            'expires_at' => $order->getData('paystand_preauth_expires_at'),
            'matches_order_total' => $this->holdMatchesOrder($order)
        ];
    }

    /**
     * Whether the quote total is still the cart total its stored hold was placed for.
     *
     * @param \Magento\Quote\Model\Quote $quote
     */
    public function holdMatchesQuote($quote): bool
    {
        $quoteTotal = $this->totals->quoteTotal($quote, (string) $quote->getData(self::CURRENCY));

        return $this->totals->matches($this->storedCartTotal($quote), $quoteTotal);
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     */
    private function holdMatchesOrder($order): bool
    {
        $orderTotal = $this->totals->orderTotal($order, (string) $order->getData(self::CURRENCY));

        return $this->totals->matches($this->storedCartTotal($order), $orderTotal);
    }

    private function storedCartTotal($entity): ?float
    {
        return $this->totals->money($entity->getData(self::CART_TOTAL));
    }

    /**
     * Stores a hold that PreauthVerifier confirmed, with the cart total it was placed for.
     *
     * @param \Magento\Quote\Model\Quote $quote
     */
    public function applyVerifiedHold($quote, array $record): void
    {
        $this->applyRecord($quote, $record);
        $quote->setData(self::CART_TOTAL, $this->totals->cartTotalOf($record));
    }

    public function applyRecord($entity, array $record, $paymentId = null): void
    {
        $amount = $record['amount'] ?? null;
        $captured = $record['amountCaptured'] ?? 0;
        $remaining = $record['amountRemaining'] ?? null;
        if ($remaining === null && $amount !== null) {
            $remaining = (float) $amount - (float) $captured;
        }

        $entity->setData('paystand_preauth_id', (string) ($record['id'] ?? $entity->getData('paystand_preauth_id')));
        $entity->setData('paystand_preauth_status', (string) ($record['status'] ?? ''));
        $entity->setData('paystand_preauth_amount', $amount);
        $entity->setData('paystand_preauth_amount_captured', $captured);
        $entity->setData('paystand_preauth_amount_remaining', $remaining);
        $entity->setData('paystand_preauth_currency', (string) ($record['currency'] ?? ''));
        $entity->setData('paystand_preauth_expires_at', $this->toUtcDatetime($record['expiresAt'] ?? null));
        if ($paymentId) {
            $entity->setData('paystand_payment_id', (string) $paymentId);
        }
    }

    /**
     * Paystand sends ISO 8601 text. The DATETIME column takes UTC 'Y-m-d H:i:s'.
     */
    private function toUtcDatetime($isoTime): ?string
    {
        $timestamp = strtotime((string) $isoTime);

        return $timestamp === false ? null : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * Paystand already captured a held order's money, so its invoice is captured offline.
     *
     * @param \Magento\Sales\Model\Order $order
     */
    public function invoiceCaptureCase($order): string
    {
        $hasHold = trim((string) $order->getData('paystand_preauth_id')) !== '';

        return $hasHold ? Invoice::CAPTURE_OFFLINE : Invoice::CAPTURE_ONLINE;
    }

    public function copyQuoteToOrder($quote, $order): void
    {
        foreach (self::COLUMNS as $column) {
            $order->setData($column, $quote->getData($column));
        }
    }

    public function persistQuote($quote): void
    {
        $this->persist('quote', (int) $quote->getId(), $quote);
    }

    public function persistOrder($order): void
    {
        $this->persist('sales_order', (int) $order->getId(), $order);
    }

    /**
     * Writes only the Paystand columns. A repository save writes the whole entity and runs the
     * quote and order plugins and observers again.
     */
    private function persist(string $table, int $entityId, $entity): void
    {
        if ($entityId <= 0) {
            return;
        }
        $bind = [];
        foreach (self::COLUMNS as $column) {
            $bind[$column] = $entity->getData($column);
        }
        if ($entity->getData('paystand_payment_id')) {
            $bind['paystand_payment_id'] = $entity->getData('paystand_payment_id');
        }
        $this->resource->getConnection()->update(
            $this->resource->getTableName($table),
            $bind,
            ['entity_id = ?' => $entityId]
        );
    }
}

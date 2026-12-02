<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Model;

use Magento\Sales\Model\Order\Invoice;

/**
 * Capture rules for a held order. Admin capture is the full remaining authorization, or a refusal.
 * Partial capture is not supported. Roadrunner still enforces over-capture.
 */
class PreauthCaptureGuard
{
    private const CAPTURABLE_STATUSES = ['authorized', 'partially_captured'];

    /**
     * @param array $hold status, remaining, expires_at, matches_order_total
     * @return string|null refusal text, or null when the capture may proceed
     */
    public function refusal(array $hold): ?string
    {
        if ((float) ($hold['remaining'] ?? 0) <= 0) {
            return 'Nothing is left to capture on this authorization.';
        }

        if (!$this->hasCapturableStatus($hold)) {
            return 'Authorization cannot be captured.';
        }

        if ($this->isExpired($hold)) {
            return 'Authorization has expired.';
        }

        if (empty($hold['matches_order_total'])) {
            return 'The order total is not the cart total the card was authorized for. Do not capture.';
        }

        return null;
    }

    public function canCapture(array $hold): bool
    {
        return $this->refusal($hold) === null;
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

    private function hasCapturableStatus(array $hold): bool
    {
        $status = strtolower(trim((string) ($hold['status'] ?? '')));

        return in_array($status, self::CAPTURABLE_STATUSES, true);
    }

    private function isExpired(array $hold): bool
    {
        $expiresAt = strtotime((string) ($hold['expires_at'] ?? ''));

        return $expiresAt !== false && $expiresAt < time();
    }
}

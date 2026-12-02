<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Model;

/**
 * Compares a Paystand hold with a Magento cart or order total. A hold is in the base or the
 * display currency, so the total is read in the hold currency.
 */
class PreauthTotals
{
    private const TOLERANCE = 0.01;

    /**
     * The cart total the hold was placed for: the fee-split subtotal, or the amount without a fee split.
     */
    public function cartTotalOf(array $record): ?float
    {
        $originalData = $record['originalData'] ?? [];
        if (is_string($originalData)) {
            $originalData = json_decode($originalData, true);
        }
        $subtotal = is_array($originalData) ? ($originalData['feeSplit']['subtotal'] ?? null) : null;

        return $this->money($subtotal ?? ($record['amount'] ?? null));
    }

    /**
     * @param \Magento\Quote\Model\Quote $quote
     */
    public function quoteTotal($quote, string $currency): ?float
    {
        return $this->totalIn($currency, [
            [$quote->getData('base_currency_code'), $quote->getData('base_grand_total')],
            [$quote->getData('quote_currency_code'), $quote->getData('grand_total')]
        ]);
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     */
    public function orderTotal($order, string $currency): ?float
    {
        return $this->totalIn($currency, [
            [$order->getData('base_currency_code'), $order->getData('base_grand_total')],
            [$order->getData('order_currency_code'), $order->getData('grand_total')]
        ]);
    }

    public function matches(?float $holdTotal, ?float $magentoTotal): bool
    {
        if ($holdTotal === null || $magentoTotal === null) {
            return false;
        }

        return abs($holdTotal - $magentoTotal) <= self::TOLERANCE;
    }

    /**
     * Whether a hold amount pays for the cart total. A payer fee can make it larger, never smaller.
     */
    public function covers(float $holdAmount, ?float $cartTotal): bool
    {
        return $cartTotal !== null && $holdAmount + self::TOLERANCE >= $cartTotal;
    }

    public function money($value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param array<int, array{0: mixed, 1: mixed}> $currencyTotals pairs of currency code and total
     */
    private function totalIn(string $currency, array $currencyTotals): ?float
    {
        $wanted = $this->currencyCode($currency);
        foreach ($currencyTotals as [$code, $total]) {
            if ($wanted !== '' && $this->currencyCode((string) $code) === $wanted) {
                return $this->money($total);
            }
        }

        return null;
    }

    private function currencyCode(string $code): string
    {
        return strtoupper(trim($code));
    }
}

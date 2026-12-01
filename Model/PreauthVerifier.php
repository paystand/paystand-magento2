<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Model;

use PayStand\PayStandMagento\Helper\PaystandApi;

/**
 * Reads a hold from Paystand and accepts it only for this quote.
 * The browser sends the hold id. Every other hold value comes from Paystand.
 */
class PreauthVerifier
{
    /** Paystand ids are alphanumeric. */
    public const PREAUTH_ID_PATTERN = '/^[a-z0-9]{16,64}$/i';

    private const AUTHORIZED = 'authorized';

    /** @var PaystandApi */
    private $api;

    /** @var PreauthTotals */
    private $totals;

    public function __construct(PaystandApi $api, PreauthTotals $totals)
    {
        $this->api = $api;
        $this->totals = $totals;
    }

    /**
     * @param \Magento\Quote\Model\Quote $quote
     * @return array|null the Paystand PreAuth record, or null when it is not a hold for this quote
     */
    public function verifiedHold($quote, string $preauthId): ?array
    {
        if (!preg_match(self::PREAUTH_ID_PATTERN, $preauthId)) {
            return null;
        }

        $result = $this->api->get('/preAuths/' . rawurlencode($preauthId), $quote->getStoreId());
        if (!$result['ok']) {
            return null;
        }
        $record = $result['body'];

        $isThisHold = (string) ($record['id'] ?? '') === $preauthId
            && strtolower((string) ($record['status'] ?? '')) === self::AUTHORIZED
            && $this->quoteIdOf($record) === (string) $quote->getId()
            && $this->isForQuoteTotal($record, $quote);

        return $isThisHold ? $record : null;
    }

    private function quoteIdOf(array $record): string
    {
        $metadata = $record['metadata'] ?? [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) ? (string) ($metadata['quote'] ?? '') : '';
    }

    /**
     * The hold must be for this cart total, in the base or the quote currency. A payer fee can
     * make the hold amount larger than the cart total, never smaller.
     */
    private function isForQuoteTotal(array $record, $quote): bool
    {
        $cartTotal = $this->totals->cartTotalOf($record);
        $quoteTotal = $this->totals->quoteTotal($quote, (string) ($record['currency'] ?? ''));
        $amount = (float) ($record['amount'] ?? 0);

        return $this->totals->matches($cartTotal, $quoteTotal) && $this->totals->covers($amount, $cartTotal);
    }
}

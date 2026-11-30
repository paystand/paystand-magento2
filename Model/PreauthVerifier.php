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
    private const TOLERANCE = 0.01;

    /** @var PaystandApi */
    private $api;

    public function __construct(PaystandApi $api)
    {
        $this->api = $api;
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
            && $this->coversQuoteTotal($record, $quote);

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
     * Checkout signs either the base or the quote currency total. A payer surcharge can make the
     * hold larger than the total, so only a smaller hold is refused.
     */
    private function coversQuoteTotal(array $record, $quote): bool
    {
        $currency = strtoupper(trim((string) ($record['currency'] ?? '')));
        $amount = (float) ($record['amount'] ?? 0);
        $totals = [
            strtoupper((string) $quote->getBaseCurrencyCode()) => (float) $quote->getBaseGrandTotal(),
            strtoupper((string) $quote->getQuoteCurrencyCode()) => (float) $quote->getGrandTotal()
        ];

        return isset($totals[$currency]) && $amount + self::TOLERANCE >= $totals[$currency];
    }
}

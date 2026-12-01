<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Model;

use Magento\Framework\DataObject;
use PayStand\PayStandMagento\Helper\PaystandApi;
use PayStand\PayStandMagento\Model\PreauthTotals;
use PayStand\PayStandMagento\Model\PreauthVerifier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * A hold is stored only when Paystand confirms it is authorized for this quote and its cart total.
 */
class PreauthVerifierTest extends TestCase
{
    private const PREAUTH_ID = 'pa0123456789abcdefgh';
    private const QUOTE_ID = 4189563;
    private const STORE_ID = 2;

    /** @var PaystandApi|MockObject */
    private $api;

    /** @var PreauthVerifier */
    private $verifier;

    /** @var DataObject */
    private $quote;

    protected function setUp(): void
    {
        $this->api = $this->createMock(PaystandApi::class);
        $this->verifier = new PreauthVerifier($this->api, new PreauthTotals());
        $this->quote = new DataObject([
            'id' => self::QUOTE_ID,
            'store_id' => self::STORE_ID,
            'base_currency_code' => 'USD',
            'base_grand_total' => 10.0,
            'quote_currency_code' => 'CAD',
            'grand_total' => 13.5
        ]);
    }

    public function testConfirmedHoldIsReturned(): void
    {
        $this->paystandReturns($this->hold());

        $this->assertSame($this->hold(), $this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldIsReadWithTheQuoteStore(): void
    {
        $this->api->expects($this->once())
            ->method('get')
            ->with('/preAuths/' . self::PREAUTH_ID, self::STORE_ID)
            ->willReturn(['ok' => true, 'body' => $this->hold(), 'error' => '']);

        $this->verifier->verifiedHold($this->quote, self::PREAUTH_ID);
    }

    public function testMalformedIdIsNotLookedUp(): void
    {
        $this->api->expects($this->never())->method('get');

        $this->verifier->verifiedHold($this->quote, 'x" OR 1=1');
    }

    public function testHoldPaystandCannotReadIsRefused(): void
    {
        $this->api->method('get')->willReturn(['ok' => false, 'body' => [], 'error' => 'Not found']);

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldThatIsNotAuthorizedIsRefused(): void
    {
        $this->paystandReturns($this->hold(['status' => 'voided']));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldForAnotherQuoteIsRefused(): void
    {
        $this->paystandReturns($this->hold(['metadata' => ['quote' => '999']]));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldWithAnotherIdIsRefused(): void
    {
        $this->paystandReturns($this->hold(['id' => 'pa9999999999999999zz']));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldBelowTheQuoteTotalIsRefused(): void
    {
        $this->paystandReturns($this->hold(['amount' => 9.5]));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldInAnotherCurrencyIsRefused(): void
    {
        $this->paystandReturns($this->hold(['currency' => 'EUR']));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldInTheQuoteCurrencyIsAccepted(): void
    {
        $this->paystandReturns($this->hold(['currency' => 'cad', 'amount' => 13.5]));

        $this->assertNotNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldWithAFeeOnTheQuoteTotalIsAccepted(): void
    {
        $this->paystandReturns($this->hold(['amount' => 11.0, 'originalData' => $this->feeSplit(10.0)]));

        $this->assertNotNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldAboveTheTotalWithoutAFeeSplitIsRefused(): void
    {
        $this->paystandReturns($this->hold(['amount' => 10.3]));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldPlacedForALargerCartIsRefused(): void
    {
        $this->paystandReturns($this->hold(['amount' => 13.2, 'originalData' => $this->feeSplit(12.0)]));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testHoldBelowItsOwnCartTotalIsRefused(): void
    {
        $this->paystandReturns($this->hold(['amount' => 9.0, 'originalData' => $this->feeSplit(10.0)]));

        $this->assertNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testOriginalDataSentAsJsonTextIsRead(): void
    {
        $this->paystandReturns($this->hold(['amount' => 11.0, 'originalData' => json_encode($this->feeSplit(10.0))]));

        $this->assertNotNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    public function testMetadataSentAsJsonTextIsRead(): void
    {
        $this->paystandReturns($this->hold(['metadata' => json_encode(['quote' => (string) self::QUOTE_ID])]));

        $this->assertNotNull($this->verifier->verifiedHold($this->quote, self::PREAUTH_ID));
    }

    private function paystandReturns(array $record): void
    {
        $this->api->method('get')->willReturn(['ok' => true, 'body' => $record, 'error' => '']);
    }

    private function feeSplit(float $subtotal): array
    {
        return ['feeSplit' => ['subtotal' => $subtotal]];
    }

    private function hold(array $overrides = []): array
    {
        return array_merge([
            'id' => self::PREAUTH_ID,
            'status' => 'authorized',
            'amount' => 10.0,
            'amountCaptured' => 0,
            'currency' => 'USD',
            'expiresAt' => '2026-12-01T00:00:00.000Z',
            'metadata' => ['source' => 'magento 2', 'quote' => (string) self::QUOTE_ID]
        ], $overrides);
    }
}

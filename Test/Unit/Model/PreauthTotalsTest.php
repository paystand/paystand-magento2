<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Model;

use Magento\Framework\DataObject;
use PayStand\PayStandMagento\Model\PreauthTotals;
use PHPUnit\Framework\TestCase;

class PreauthTotalsTest extends TestCase
{
    private PreauthTotals $totals;

    protected function setUp(): void
    {
        $this->totals = new PreauthTotals();
    }

    public function testCartTotalIsTheFeeSplitSubtotal(): void
    {
        $record = ['amount' => 31.89, 'originalData' => ['feeSplit' => ['subtotal' => '28.99']]];

        $this->assertSame(28.99, $this->totals->cartTotalOf($record));
    }

    public function testCartTotalWithoutAFeeSplitIsTheAmount(): void
    {
        $this->assertSame(28.99, $this->totals->cartTotalOf(['amount' => '28.99']));
    }

    public function testCartTotalIsReadFromOriginalDataSentAsJsonText(): void
    {
        $record = ['amount' => 31.89, 'originalData' => json_encode(['feeSplit' => ['subtotal' => 28.99]])];

        $this->assertSame(28.99, $this->totals->cartTotalOf($record));
    }

    public function testCartTotalOfARecordWithoutAnAmountIsNull(): void
    {
        $this->assertNull($this->totals->cartTotalOf([]));
    }

    public function testQuoteTotalIsReadInTheBaseCurrency(): void
    {
        $this->assertSame(10.0, $this->totals->quoteTotal($this->quote(), 'usd'));
    }

    public function testQuoteTotalIsReadInTheQuoteCurrency(): void
    {
        $this->assertSame(13.5, $this->totals->quoteTotal($this->quote(), 'CAD'));
    }

    public function testQuoteTotalInAnotherCurrencyIsNull(): void
    {
        $this->assertNull($this->totals->quoteTotal($this->quote(), 'EUR'));
    }

    public function testOrderTotalIsReadInTheOrderCurrency(): void
    {
        $order = new DataObject(['base_currency_code' => 'USD', 'order_currency_code' => 'CAD', 'grand_total' => 13.5]);

        $this->assertSame(13.5, $this->totals->orderTotal($order, 'CAD'));
    }

    public function testTotalsOneCentApartMatch(): void
    {
        $this->assertTrue($this->totals->matches(10.0, 10.01));
    }

    public function testTotalsTwoCentsApartDoNotMatch(): void
    {
        $this->assertFalse($this->totals->matches(10.0, 10.02));
    }

    public function testAMissingTotalDoesNotMatch(): void
    {
        $this->assertFalse($this->totals->matches(null, 10.0));
    }

    public function testHoldWithAPayerFeeCoversTheCartTotal(): void
    {
        $this->assertTrue($this->totals->covers(10.30, 10.0));
    }

    public function testHoldBelowTheCartTotalDoesNotCoverIt(): void
    {
        $this->assertFalse($this->totals->covers(9.98, 10.0));
    }

    public function testHoldDoesNotCoverAMissingCartTotal(): void
    {
        $this->assertFalse($this->totals->covers(10.0, null));
    }

    private function quote(array $overrides = []): DataObject
    {
        return new DataObject($overrides + [
            'paystand_preauth_currency' => 'USD',
            'base_currency_code' => 'USD',
            'base_grand_total' => '10.00',
            'quote_currency_code' => 'CAD',
            'grand_total' => '13.50'
        ]);
    }
}

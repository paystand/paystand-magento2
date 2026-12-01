<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Helper;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order\Invoice;
use PayStand\PayStandMagento\Helper\PreauthStore;
use PayStand\PayStandMagento\Model\PreauthTotals;
use PHPUnit\Framework\TestCase;

class PreauthStoreTest extends TestCase
{
    public function testIsoExpiryIsStoredAsUtcDatetime(): void
    {
        $entity = $this->applied(['expiresAt' => '2026-12-01T08:30:00.000Z']);

        $this->assertSame('2026-12-01 08:30:00', $entity->getData('paystand_preauth_expires_at'));
    }

    public function testExpiryWithAnOffsetIsConvertedToUtc(): void
    {
        $entity = $this->applied(['expiresAt' => '2026-12-01T00:30:00-08:00']);

        $this->assertSame('2026-12-01 08:30:00', $entity->getData('paystand_preauth_expires_at'));
    }

    public function testMissingExpiryIsStoredAsNull(): void
    {
        $entity = $this->applied([]);

        $this->assertNull($entity->getData('paystand_preauth_expires_at'));
    }

    public function testRemainingIsTheAmountLessTheCaptured(): void
    {
        $entity = $this->applied(['amount' => 10.0, 'amountCaptured' => 4.0]);

        $this->assertEquals(6.0, $entity->getData('paystand_preauth_amount_remaining'));
    }

    public function testVerifiedHoldStoresTheFeeSplitSubtotalAsTheCartTotal(): void
    {
        $quote = new DataObject();

        $this->store()->applyVerifiedHold($quote, ['amount' => 11.0, 'originalData' => ['feeSplit' => ['subtotal' => 10.0]]]);

        $this->assertSame(10.0, $quote->getData('paystand_preauth_cart_total'));
    }

    public function testVerifiedHoldWithoutAFeeSplitStoresTheAmountAsTheCartTotal(): void
    {
        $quote = new DataObject();

        $this->store()->applyVerifiedHold($quote, ['amount' => 10.0]);

        $this->assertSame(10.0, $quote->getData('paystand_preauth_cart_total'));
    }

    public function testCartTotalIsCopiedToTheOrder(): void
    {
        $order = new DataObject();

        $this->store()->copyQuoteToOrder(new DataObject(['paystand_preauth_cart_total' => 10.0]), $order);

        $this->assertSame(10.0, $order->getData('paystand_preauth_cart_total'));
    }

    public function testCaptureHoldReportsWhetherTheOrderTotalMatches(): void
    {
        $order = new DataObject([
            'paystand_preauth_currency' => 'USD',
            'paystand_preauth_cart_total' => 10.0,
            'base_currency_code' => 'USD',
            'base_grand_total' => 12.0
        ]);

        $this->assertFalse($this->store()->captureHold($order)['matches_order_total']);
    }

    public function testStoredHoldMatchesAnUnchangedQuote(): void
    {
        $this->assertTrue($this->store()->holdMatchesQuote($this->heldQuote('10.00')));
    }

    public function testStoredHoldDoesNotMatchAChangedQuote(): void
    {
        $this->assertFalse($this->store()->holdMatchesQuote($this->heldQuote('12.00')));
    }

    public function testHoldStoredWithoutACartTotalDoesNotMatch(): void
    {
        $this->assertFalse($this->store()->holdMatchesQuote($this->heldQuote(null)));
    }

    public function testHeldOrderIsInvoicedOffline(): void
    {
        $order = new DataObject(['paystand_preauth_id' => 'pa0123456789abcdefgh']);

        $this->assertSame(Invoice::CAPTURE_OFFLINE, $this->store()->invoiceCaptureCase($order));
    }

    public function testOrderWithoutAHoldIsInvoicedOnline(): void
    {
        $this->assertSame(Invoice::CAPTURE_ONLINE, $this->store()->invoiceCaptureCase(new DataObject()));
    }

    private function applied(array $record): DataObject
    {
        $entity = new DataObject();
        $this->store()->applyRecord($entity, $record);

        return $entity;
    }

    private function heldQuote(?string $cartTotal): DataObject
    {
        return new DataObject([
            'paystand_preauth_currency' => 'USD',
            'paystand_preauth_cart_total' => $cartTotal,
            'base_currency_code' => 'USD',
            'base_grand_total' => '10.00'
        ]);
    }

    private function store(): PreauthStore
    {
        return new PreauthStore($this->createMock(ResourceConnection::class), new PreauthTotals());
    }
}

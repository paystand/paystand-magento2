<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Plugin;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use PayStand\PayStandMagento\Helper\PreauthStore;
use PayStand\PayStandMagento\Model\PreauthTotals;
use PayStand\PayStandMagento\Plugin\HeldQuoteSubmit;
use PHPUnit\Framework\TestCase;

/**
 * placeOrder for a held quote goes ahead only at the cart total the card was authorized for.
 */
class HeldQuoteSubmitTest extends TestCase
{
    private HeldQuoteSubmit $plugin;

    protected function setUp(): void
    {
        $store = new PreauthStore($this->createMock(ResourceConnection::class), new PreauthTotals());
        $this->plugin = new HeldQuoteSubmit($store);
    }

    public function testHeldQuoteAtTheAuthorizedTotalIsPlaced(): void
    {
        $this->expectNotToPerformAssertions();

        $this->submit($this->heldQuote('10.00'));
    }

    public function testHeldQuoteAtAnotherTotalIsRefused(): void
    {
        $this->expectException(LocalizedException::class);

        $this->submit($this->heldQuote('12.00'));
    }

    public function testQuoteWithACapturedPaymentIsLeftToTheCapturedCartGuard(): void
    {
        $this->expectNotToPerformAssertions();

        $this->submit($this->heldQuote('12.00', ['paystand_payment_id' => 'pay-1']));
    }

    public function testQuoteWithoutAHoldIsPlaced(): void
    {
        $this->expectNotToPerformAssertions();

        $this->submit($this->quote([]));
    }

    private function submit(Quote $quote): void
    {
        $this->plugin->beforeSubmit($this->createMock(QuoteManagement::class), $quote);
    }

    private function heldQuote(string $heldCartTotal, array $overrides = []): Quote
    {
        return $this->quote($overrides + [
            'paystand_preauth_id' => 'pa0123456789abcdefgh',
            'paystand_preauth_currency' => 'USD',
            'paystand_preauth_cart_total' => $heldCartTotal,
            'base_currency_code' => 'USD',
            'base_grand_total' => '10.00'
        ]);
    }

    private function quote(array $data): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getData'])
            ->getMock();
        $quote->method('getData')->willReturnCallback(function ($key) use ($data) {
            return $data[$key] ?? null;
        });

        return $quote;
    }
}

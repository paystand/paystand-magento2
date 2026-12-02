<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Model;

use Magento\Framework\DataObject;
use Magento\Sales\Model\Order\Invoice;
use PayStand\PayStandMagento\Model\PreauthCaptureGuard;
use PHPUnit\Framework\TestCase;

class PreauthCaptureGuardTest extends TestCase
{
    private const FUTURE = '2099-01-01 00:00:00';
    private const PAST = '2000-01-01 00:00:00';

    private PreauthCaptureGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new PreauthCaptureGuard();
    }

    public function testHeldOrderIsInvoicedOffline(): void
    {
        $order = new DataObject(['paystand_preauth_id' => 'pa0123456789abcdefgh']);

        $this->assertSame(Invoice::CAPTURE_OFFLINE, $this->guard->invoiceCaptureCase($order));
    }

    public function testOrderWithoutAHoldIsInvoicedOnline(): void
    {
        $this->assertSame(Invoice::CAPTURE_ONLINE, $this->guard->invoiceCaptureCase(new DataObject()));
    }

    public function testOpenAuthorizedHoldPasses(): void
    {
        $this->assertNull($this->guard->refusal($this->hold('authorized', '10.00', self::FUTURE)));
    }

    public function testRemainingOfPartiallyCapturedHoldPasses(): void
    {
        $this->assertNull($this->guard->refusal($this->hold('partially_captured', '6.00', self::FUTURE)));
    }

    public function testHoldWithNothingLeftIsRefused(): void
    {
        $this->assertSame(
            'Nothing is left to capture on this authorization.',
            $this->guard->refusal($this->hold('partially_captured', '0', self::FUTURE))
        );
    }

    public function testVoidedHoldIsRefused(): void
    {
        $this->assertSame(
            'Authorization cannot be captured.',
            $this->guard->refusal($this->hold('voided', '10.00', ''))
        );
    }

    public function testCapturedHoldIsRefused(): void
    {
        $this->assertSame(
            'Authorization cannot be captured.',
            $this->guard->refusal($this->hold('captured', '10.00', self::FUTURE))
        );
    }

    public function testExpiredHoldIsRefused(): void
    {
        $this->assertSame(
            'Authorization has expired.',
            $this->guard->refusal($this->hold('authorized', '10.00', self::PAST))
        );
    }

    public function testHoldWithoutExpiryPasses(): void
    {
        $this->assertNull($this->guard->refusal($this->hold('authorized', '10.00', null)));
    }

    public function testOrderTotalThatIsNotTheHeldCartTotalIsRefused(): void
    {
        $hold = ['matches_order_total' => false] + $this->hold('authorized', '10.00', self::FUTURE);

        $this->assertSame(
            'The order total is not the cart total the card was authorized for. Do not capture.',
            $this->guard->refusal($hold)
        );
    }

    public function testCanCaptureOpenHold(): void
    {
        $this->assertTrue($this->guard->canCapture($this->hold('authorized', '10.00', self::FUTURE)));
    }

    public function testCannotCaptureExpiredHold(): void
    {
        $this->assertFalse($this->guard->canCapture($this->hold('authorized', '10.00', self::PAST)));
    }

    private function hold(string $status, string $remaining, ?string $expiresAt): array
    {
        return [
            'status' => $status,
            'remaining' => $remaining,
            'expires_at' => $expiresAt,
            'matches_order_total' => true
        ];
    }
}

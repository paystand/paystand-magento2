<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Helper;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use PayStand\PayStandMagento\Helper\PreauthStore;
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

    private function applied(array $record): DataObject
    {
        $entity = new DataObject();
        (new PreauthStore($this->createMock(ResourceConnection::class)))->applyRecord($entity, $record);

        return $entity;
    }
}

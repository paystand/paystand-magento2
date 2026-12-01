<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Controller\Checkout;

use Magento\Framework\Controller\Result\Json as JsonResult;
use Magento\Framework\DataObject;
use PayStand\PayStandMagento\Controller\Checkout\SavePaymentData;
use PayStand\PayStandMagento\Helper\PreauthStore;
use PayStand\PayStandMagento\Model\PreauthVerifier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The checkout stores a hold only after Paystand confirms it. The browser's hold values are not used.
 */
class SavePaymentDataHoldTest extends TestCase
{
    private const PREAUTH_ID = 'pa0123456789abcdefgh';

    /** @var SavePaymentData */
    private $controller;

    /** @var PreauthVerifier|MockObject */
    private $verifier;

    /** @var PreauthStore|MockObject */
    private $store;

    /** @var JsonResult|MockObject */
    private $result;

    /** @var array|null */
    private $response;

    /** @var int|null */
    private $httpCode;

    protected function setUp(): void
    {
        $this->response = null;
        $this->httpCode = null;
        $this->controller = $this->getMockBuilder(SavePaymentData::class)
            ->disableOriginalConstructor()
            ->onlyMethods([])
            ->getMock();
        $this->verifier = $this->createMock(PreauthVerifier::class);
        $this->store = $this->createMock(PreauthStore::class);

        $this->result = $this->createMock(JsonResult::class);
        $this->result->method('setHttpResponseCode')->willReturnCallback(function ($code) {
            $this->httpCode = $code;
            return $this->result;
        });
        $this->result->method('setData')->willReturnCallback(function ($data) {
            $this->response = $data;
            return $this->result;
        });

        $this->set('preauthVerifier', $this->verifier);
        $this->set('preauthStore', $this->store);
        $this->set('logger', $this->getMockForAbstractClass(LoggerInterface::class));
    }

    public function testUnconfirmedHoldIsRefused(): void
    {
        $this->verifier->method('verifiedHold')->willReturn(null);

        $this->saveHold();

        $this->assertSame('PREAUTH_NOT_VERIFIED', $this->response['error']['code']);
    }

    public function testUnconfirmedHoldGetsBadRequest(): void
    {
        $this->verifier->method('verifiedHold')->willReturn(null);

        $this->saveHold();

        $this->assertSame(400, $this->httpCode);
    }

    public function testUnconfirmedHoldIsNotStored(): void
    {
        $this->verifier->method('verifiedHold')->willReturn(null);
        $this->store->expects($this->never())->method('persistQuote');

        $this->saveHold();
    }

    public function testConfirmedHoldStoresThePaystandRecord(): void
    {
        $record = ['id' => self::PREAUTH_ID, 'status' => 'authorized', 'amount' => 10.0];
        $this->verifier->method('verifiedHold')->willReturn($record);
        $this->store->expects($this->once())->method('applyVerifiedHold')->with($this->anything(), $record);

        $this->saveHold();
    }

    public function testConfirmedHoldIsPersisted(): void
    {
        $this->verifier->method('verifiedHold')->willReturn(['id' => self::PREAUTH_ID]);
        $this->store->expects($this->once())->method('persistQuote');

        $this->saveHold();
    }

    private function saveHold(): void
    {
        $method = new \ReflectionMethod(SavePaymentData::class, 'saveHold');
        $method->setAccessible(true);
        $method->invoke($this->controller, $this->result, new DataObject(['id' => 7]), self::PREAUTH_ID);
    }

    private function set(string $name, $value): void
    {
        $property = new \ReflectionProperty(SavePaymentData::class, $name);
        $property->setAccessible(true);
        $property->setValue($this->controller, $value);
    }
}

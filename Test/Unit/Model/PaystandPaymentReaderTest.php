<?php

declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PayStand\PayStandMagento\Model\PaystandPaymentReader;
use Psr\Log\LoggerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PaystandPaymentReaderTest extends TestCase
{
    /** @var Curl|MockObject */
    private $curl;

    /** @var PaystandPaymentReader */
    private $reader;

    protected function setUp(): void
    {
        $this->curl = $this->getMockBuilder(Curl::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setHeaders', 'setTimeout', 'get', 'post', 'getStatus', 'getBody'])
            ->getMock();
        $curlFactory = $this->getMockBuilder(CurlFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $curlFactory->method('create')->willReturn($this->curl);
        $scopeConfig = $this->getMockBuilder(ScopeConfigInterface::class)->getMockForAbstractClass();

        $logger = $this->getMockBuilder(LoggerInterface::class)->getMockForAbstractClass();

        $this->reader = new PaystandPaymentReader($scopeConfig, $curlFactory, $logger);
    }

    public function testAccessTokenComesFromTheTokenResponse(): void
    {
        $this->answer(200, '{"access_token":"tok-1"}');

        $this->assertSame('tok-1', $this->reader->accessToken());
    }

    public function testAccessTokenIsReusedForTheRestOfTheRequest(): void
    {
        $this->answer(200, '{"access_token":"tok-1"}');
        $this->curl->expects($this->once())->method('post');

        $this->reader->accessToken();
        $this->reader->accessToken();
    }

    public function testAccessTokenIsNullOnANonOkAnswer(): void
    {
        $this->answer(500, '{"access_token":"tok-1"}');

        $this->assertNull($this->reader->accessToken());
    }

    public function testAccessTokenIsNullWhenPaystandSendsNone(): void
    {
        $this->curl->method('getBody')->willReturn('{"error":"invalid_client"}');

        $this->assertNull($this->reader->accessToken());
    }

    public function testAccessTokenIsNullWhenTheCallFails(): void
    {
        $this->curl->method('post')->willThrowException(new \Exception('timed out'));

        $this->assertNull($this->reader->accessToken());
    }

    public function testTokenCallIsBoundedByTheTimeout(): void
    {
        $this->curl->expects($this->once())->method('setTimeout')->with(PaystandPaymentReader::TIMEOUT_SECONDS);

        $this->reader->accessToken();
    }

    public function testReadReturnsThePayment(): void
    {
        $this->answer(200, '{"id":"pay-1","status":"posted","meta":{"quote":"42"}}');

        $this->assertSame('42', $this->reader->read('pay-1', 'tok-1')->payment()['meta']['quote']);
    }

    public function testReadReportsANonOkAnswer(): void
    {
        $this->answer(404, '{}');

        $this->assertSame('http_404', $this->reader->read('pay-1', 'tok-1')->failure());
    }

    public function testReadRefusesAnotherPayment(): void
    {
        $this->answer(200, '{"id":"pay-2","status":"posted"}');

        $this->assertSame('id_mismatch', $this->reader->read('pay-1', 'tok-1')->failure());
    }

    public function testReadRefusesAPaymentWithoutStatus(): void
    {
        $this->answer(200, '{"id":"pay-1","status":""}');

        $this->assertSame('bad_body', $this->reader->read('pay-1', 'tok-1')->failure());
    }

    public function testReadWithoutTokenMakesNoCall(): void
    {
        $this->curl->expects($this->never())->method('get');

        $this->assertSame('no_token', $this->reader->read('pay-1', '')->failure());
    }

    private function answer(int $httpStatus, string $body): void
    {
        $this->curl->method('getStatus')->willReturn($httpStatus);
        $this->curl->method('getBody')->willReturn($body);
    }
}

<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Test\Unit\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use PayStand\PayStandMagento\Helper\PaystandApi;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PaystandApiTest extends TestCase
{
    private const STORE_ID = 1;
    private const CUSTOMER_ID_PATH = 'payment/paystandmagento/customer_id';

    public function testCallWithoutACustomerIdIsRefused(): void
    {
        $result = $this->api([
            PaystandApi::CONFIG_CLIENT_ID => 'client-id',
            PaystandApi::CONFIG_CLIENT_SECRET => 'client-secret'
        ])->get('/preAuths/pa1', self::STORE_ID);

        $this->assertSame('Paystand customer id is not configured.', $result['error']);
    }

    public function testCallWithoutClientCredentialsIsRefused(): void
    {
        $result = $this->api([self::CUSTOMER_ID_PATH => 'customer-1'])->get('/preAuths/pa1', self::STORE_ID);

        $this->assertSame('Paystand token is not available.', $result['error']);
    }

    public function testRefusedCallIsNotOk(): void
    {
        $result = $this->api([])->post('/preAuths/pa1/capture', [], self::STORE_ID);

        $this->assertFalse($result['ok']);
    }

    /**
     * @param array<string, string> $config store config values by path
     */
    private function api(array $config): PaystandApi
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static function (string $path) use ($config) {
                return $config[$path] ?? null;
            }
        );

        return new PaystandApi($scopeConfig, $this->createMock(LoggerInterface::class));
    }
}

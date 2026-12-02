<?php
declare(strict_types=1);

namespace PayStand\PayStandMagento\Helper;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Client-credentials calls to Paystand with the credentials of one store.
 */
class PaystandApi
{
    public const CONFIG_CLIENT_ID = 'payment/paystandmagento/client_id';
    public const CONFIG_CLIENT_SECRET = 'payment/paystandmagento/client_secret';
    private const CONFIG_CUSTOMER_ID = 'payment/paystandmagento/customer_id';
    private const CONFIG_USE_SANDBOX = 'payment/paystandmagento/use_sandbox';
    private const BASE_URL = 'https://api.paystand.com/v3';
    private const SANDBOX_BASE_URL = 'https://api.paystand.co/v3';
    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const TIMEOUT_SECONDS = 30;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var array<string, string> access tokens by store, for the life of this request
     */
    private $tokens = [];

    public function __construct(ScopeConfigInterface $scopeConfig, LoggerInterface $logger)
    {
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
    }

    public function get(string $path, $storeId): array
    {
        return $this->request('GET', $path, null, $storeId);
    }

    public function post(string $path, array $body, $storeId): array
    {
        return $this->request('POST', $path, $body, $storeId);
    }

    private function request(string $method, string $path, ?array $body, $storeId): array
    {
        // An app token reaches merchant resources only with the merchant named in X-CUSTOMER-ID.
        $customerId = trim((string) $this->config(self::CONFIG_CUSTOMER_ID, $storeId));
        if ($customerId === '') {
            return $this->failure('Paystand customer id is not configured.');
        }
        $token = $this->token($storeId);
        if ($token === null) {
            return $this->failure('Paystand token is not available.');
        }

        $ch = curl_init($this->baseUrl($storeId) . $path);
        $headers = [
            'Authorization: Bearer ' . $token,
            'X-CUSTOMER-ID: ' . $customerId,
            'Accept: application/json',
            'Content-Type: application/json'
        ];
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        [$raw, $status] = $this->execute($ch, $method . ' ' . $path);

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $error = '';
        if ($status < 200 || $status >= 300) {
            $error = (string) ($decoded['explanation'] ?? $decoded['message'] ?? ('Paystand returned HTTP ' . $status));
        }

        return ['ok' => $error === '', 'body' => $decoded, 'error' => $error];
    }

    private function failure(string $error): array
    {
        return ['ok' => false, 'body' => [], 'error' => $error];
    }

    private function token($storeId): ?string
    {
        $storeKey = (string) $storeId;
        if (isset($this->tokens[$storeKey])) {
            return $this->tokens[$storeKey];
        }

        $token = $this->requestToken($storeId);
        if ($token !== null) {
            $this->tokens[$storeKey] = $token;
        }

        return $token;
    }

    private function requestToken($storeId): ?string
    {
        $clientId = (string) $this->config(self::CONFIG_CLIENT_ID, $storeId);
        $clientSecret = (string) $this->config(self::CONFIG_CLIENT_SECRET, $storeId);
        if ($clientId === '' || $clientSecret === '') {
            return null;
        }

        $ch = curl_init($this->baseUrl($storeId) . '/oauth/token');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'scope' => 'auth'
        ]));
        [$raw] = $this->execute($ch, 'POST /oauth/token');
        $decoded = json_decode((string) $raw, true);

        $token = is_array($decoded) ? (string) ($decoded['access_token'] ?? '') : '';

        return $token === '' ? null : $token;
    }

    /**
     * Runs the call and logs a transport failure or a non-2xx status. The body is not logged.
     *
     * @return array{0: string|false, 1: int}
     */
    private function execute($ch, string $call): array
    {
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::TIMEOUT_SECONDS);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $transportError = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $status < 200 || $status >= 300) {
            $this->logger->warning('>>>>> PAYSTAND-API: ' . $call . ' failed. HTTP ' . $status . ' ' . $transportError);
        }

        return [$raw, $status];
    }

    private function baseUrl($storeId): string
    {
        return $this->config(self::CONFIG_USE_SANDBOX, $storeId) ? self::SANDBOX_BASE_URL : self::BASE_URL;
    }

    private function config(string $path, $storeId)
    {
        return $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}

<?php

declare(strict_types=1);

namespace PayStand\PayStandMagento\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads payments from the Paystand API. Payment data from the browser is not trusted,
 * so the webhook and order placement both read the payment here.
 */
class PaystandPaymentReader
{
    public const CUSTOMER_ID = 'payment/paystandmagento/customer_id';
    public const CLIENT_ID = 'payment/paystandmagento/client_id';
    public const CLIENT_SECRET = 'payment/paystandmagento/client_secret';
    public const USE_SANDBOX = 'payment/paystandmagento/use_sandbox';
    public const SANDBOX_BASE_URL = 'https://api.paystand.co/v3';
    public const BASE_URL = 'https://api.paystand.com/v3';

    /** Longest wait for one Paystand call. Order placement and the webhook wait on it. */
    public const TIMEOUT_SECONDS = 3;

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    /** @var CurlFactory */
    private $curlFactory;

    /** @var LoggerInterface */
    private $logger;

    /** @var string|null Reused for the rest of the request. */
    private $token;

    public function __construct(ScopeConfigInterface $scopeConfig, CurlFactory $curlFactory, LoggerInterface $logger)
    {
        $this->scopeConfig = $scopeConfig;
        $this->curlFactory = $curlFactory;
        $this->logger = $logger;
    }

    /**
     * Returns an OAuth access token, or null when Paystand does not give one.
     */
    public function accessToken(): ?string
    {
        if ($this->token === null) {
            $this->token = $this->requestToken();
        }
        return $this->token;
    }

    private function requestToken(): ?string
    {
        $credentials = [
            'grant_type'    => 'client_credentials',
            'scope'         => 'auth',
            'client_id'     => $this->config(self::CLIENT_ID),
            'client_secret' => $this->config(self::CLIENT_SECRET),
        ];
        try {
            $curl = $this->curlFactory->create();
            $curl->setHeaders(['Content-Type' => 'application/json', 'Accept' => 'application/json']);
            $curl->setTimeout(self::TIMEOUT_SECONDS);
            $curl->post($this->baseUrl() . '/oauth/token', (string)json_encode($credentials));
        } catch (\Throwable $e) {
            $this->logger->error('>>>>> PAYSTAND-TOKEN: Token request failed: ' . $e->getMessage());
            return null;
        }
        $response = json_decode((string)$curl->getBody());
        $token = is_object($response) ? ($response->access_token ?? null) : null;
        if ((int)$curl->getStatus() === 200 && is_string($token) && $token !== '') {
            return $token;
        }
        $this->logger->error('>>>>> PAYSTAND-TOKEN: No access token in the answer, HTTP ' . (int)$curl->getStatus());
        return null;
    }

    /**
     * Reads one payment. The read fails unless Paystand answers 200 with this payment
     * and a status.
     */
    public function read(string $paymentId, string $accessToken): PaymentRead
    {
        if ($accessToken === '') {
            return PaymentRead::failed('no_token');
        }
        if ($paymentId === '') {
            return PaymentRead::failed('no_payment_id');
        }

        try {
            $curl = $this->curlFactory->create();
            $curl->setHeaders([
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $accessToken,
                'x-customer-id' => $this->config(self::CUSTOMER_ID),
            ]);
            $curl->setTimeout(self::TIMEOUT_SECONDS);
            $curl->get($this->baseUrl() . '/payments/' . rawurlencode($paymentId));
        } catch (\Throwable $e) {
            return PaymentRead::failed('curl:' . $e->getMessage());
        }

        if ((int)$curl->getStatus() !== 200) {
            return PaymentRead::failed('http_' . (int)$curl->getStatus());
        }
        $payment = json_decode((string)$curl->getBody(), true);
        if (!is_array($payment) || !is_string($payment['status'] ?? null) || trim($payment['status']) === '') {
            return PaymentRead::failed('bad_body');
        }
        if (isset($payment['id']) && (string)$payment['id'] !== $paymentId) {
            return PaymentRead::failed('id_mismatch');
        }
        return PaymentRead::found($payment);
    }

    public function baseUrl(): string
    {
        return $this->scopeConfig->getValue(self::USE_SANDBOX, ScopeInterface::SCOPE_STORE)
            ? self::SANDBOX_BASE_URL
            : self::BASE_URL;
    }

    private function config(string $path): string
    {
        return (string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE);
    }
}

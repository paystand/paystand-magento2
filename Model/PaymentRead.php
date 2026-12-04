<?php

declare(strict_types=1);

namespace PayStand\PayStandMagento\Model;

/**
 * The result of reading one payment from Paystand: the payment, or why it could not be read.
 */
class PaymentRead
{
    /** @var array<string, mixed>|null */
    private $payment;

    /** @var string|null */
    private $failure;

    /**
     * @param array<string, mixed>|null $payment
     */
    private function __construct(?array $payment, ?string $failure)
    {
        $this->payment = $payment;
        $this->failure = $failure;
    }

    /**
     * @param array<string, mixed> $payment
     */
    public static function found(array $payment): self
    {
        return new self($payment, null);
    }

    public static function failed(string $reason): self
    {
        return new self(null, $reason);
    }

    public function isFound(): bool
    {
        return $this->payment !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function payment(): array
    {
        return $this->payment ?? [];
    }

    /** Lowercase status, or '' when the read failed. */
    public function status(): string
    {
        return strtolower(trim((string)($this->payment['status'] ?? '')));
    }

    public function failure(): string
    {
        return (string)$this->failure;
    }
}

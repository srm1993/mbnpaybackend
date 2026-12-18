<?php

namespace App\Services\Providers;

final class ProviderStatusResult
{
    public const SUCCESS = 'success';
    public const PENDING = 'pending';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown'; // network error / ambiguous - never treated as final

    public function __construct(
        public readonly string $status,
        public readonly ?int $amount = null,        // paise as reported by provider
        public readonly ?string $currency = 'INR',
        public readonly ?string $providerOrderId = null,
        public readonly ?string $providerPaymentId = null,
        public readonly ?string $utr = null,
        public readonly ?string $paymentMethod = null,
        public readonly ?string $message = null,
        public readonly array $raw = [],
    ) {}

    public static function unknown(string $message, array $raw = []): self
    {
        return new self(self::UNKNOWN, message: $message, raw: $raw);
    }
}

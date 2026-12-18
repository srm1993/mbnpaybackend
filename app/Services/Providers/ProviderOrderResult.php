<?php

namespace App\Services\Providers;

final class ProviderOrderResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $providerOrderId = null,
        public readonly ?string $paymentUrl = null,   // upi://pay?... deep link or hosted URL
        public readonly ?string $qrPayload = null,
        public readonly ?string $error = null,
        public readonly array $raw = [],
        // true = provider definitely did not create anything, safe to fail over to another provider
        public readonly bool $safeToRetry = false,
    ) {}
}

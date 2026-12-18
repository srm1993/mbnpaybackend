<?php

namespace App\Services\Providers\Adapters;

use App\Models\ProviderAccount;
use App\Models\Transaction;
use App\Services\Providers\PaymentProviderAdapter;
use App\Services\Providers\ProviderStatusResult;

abstract class BaseAdapter implements PaymentProviderAdapter
{
    protected ProviderAccount $account;

    public function setAccount(ProviderAccount $account): static
    {
        $this->account = $account;
        return $this;
    }

    protected function cred(string $key, ?string $default = null): ?string
    {
        return $this->account->credentials[$key] ?? $default;
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        return $this->account->settings[$key] ?? $default;
    }

    protected function callbackUrl(): string
    {
        return rtrim(config('app.url'), '/').'/api/webhooks/provider/'.$this->account->provider->code.'/'.$this->account->id;
    }

    public function fetchRefundStatus(Transaction $txn, string $refundRef): ProviderStatusResult
    {
        return ProviderStatusResult::unknown('Refund status lookup not implemented for this provider.');
    }

    public function createPayout(Transaction $txn): ProviderStatusResult
    {
        return ProviderStatusResult::unknown('Payouts are not implemented for this provider yet.');
    }

    public function fetchPayoutStatus(Transaction $txn): ProviderStatusResult
    {
        return ProviderStatusResult::unknown('Payouts are not implemented for this provider yet.');
    }
}

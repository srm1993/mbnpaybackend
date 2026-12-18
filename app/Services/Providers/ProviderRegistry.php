<?php

namespace App\Services\Providers;

use App\Models\ProviderAccount;
use InvalidArgumentException;

class ProviderRegistry
{
    public function for(ProviderAccount $account): PaymentProviderAdapter
    {
        $account->loadMissing('provider');
        $class = config('mbnpay.adapters.'.$account->provider->adapter);
        if (! $class || ! class_exists($class)) {
            throw new InvalidArgumentException("No adapter registered for provider '{$account->provider->adapter}'.");
        }
        /** @var PaymentProviderAdapter $adapter */
        $adapter = app($class);
        return $adapter->setAccount($account);
    }

    public function available(): array
    {
        return array_keys(config('mbnpay.adapters', []));
    }
}

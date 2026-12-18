<?php

namespace App\Models;

use App\Services\Providers\PaymentProviderAdapter;
use App\Services\Providers\ProviderRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProviderAccount extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function provider(): BelongsTo { return $this->belongsTo(Provider::class); }
    public function services(): HasMany { return $this->hasMany(ProviderService::class); }

    public function adapter(): PaymentProviderAdapter
    {
        return app(ProviderRegistry::class)->for($this);
    }

    /** Provider + account both switched on and provider not marked down. */
    public function isUsable(): bool
    {
        return $this->is_active && $this->provider?->is_active && $this->provider?->health !== 'down';
    }

    /** Masked view of credentials for the admin UI. */
    public function maskedCredentials(): array
    {
        return collect($this->credentials ?? [])->map(function ($v) {
            $v = (string) $v;
            return strlen($v) <= 6 ? '******' : substr($v, 0, 4).str_repeat('*', 8).substr($v, -2);
        })->all();
    }
}

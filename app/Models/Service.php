<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_live_ready' => 'boolean',
        ];
    }

    public function providerServices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProviderService::class);
    }
}

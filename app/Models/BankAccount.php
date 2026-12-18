<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankAccount extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['account_number'];

    protected $appends = ['masked_account_number'];

    protected function casts(): array
    {
        return ['account_number' => 'encrypted', 'is_verified' => 'boolean'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    public function getMaskedAccountNumberAttribute(): string
    {
        return 'XXXXXX'.$this->account_last4;
    }

    public function setAccountNumberPlain(string $number): void
    {
        $this->account_number = $number;
        $this->account_last4 = substr($number, -4);
    }
}

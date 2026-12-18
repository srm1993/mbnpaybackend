<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerAccount extends Model
{
    // Balances can only be changed by LedgerService. Never mass-assign balance from controllers.
    protected $guarded = ['id', 'balance', 'held_balance'];

    protected function casts(): array
    {
        return ['allow_negative' => 'boolean'];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function entries(): HasMany { return $this->hasMany(LedgerEntry::class); }

    /** Assets and expenses grow with debits; liabilities and income grow with credits. */
    public function isDebitNormal(): bool
    {
        return in_array($this->type, ['asset', 'expense'], true);
    }

    public function availableBalance(): int
    {
        return (int) $this->balance - (int) $this->held_balance;
    }
}

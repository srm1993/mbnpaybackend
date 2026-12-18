<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Transaction extends Model
{
    public const FINAL_STATUSES = ['success', 'failed', 'expired', 'refunded'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'customer' => 'array',
            'beneficiary' => 'array',
            'pricing_snapshot' => 'array',
            'meta' => 'array',
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function partner(): BelongsTo { return $this->belongsTo(User::class, 'partner_id'); }
    public function service(): BelongsTo { return $this->belongsTo(Service::class); }
    public function providerAccount(): BelongsTo { return $this->belongsTo(ProviderAccount::class); }
    public function histories(): HasMany { return $this->hasMany(TransactionStatusHistory::class); }
    public function refunds(): HasMany { return $this->hasMany(Refund::class); }

    public static function newRef(string $direction): string
    {
        return ($direction === 'payout' ? 'MBNPO' : 'MBNPI').now()->format('ymd').strtoupper(Str::random(10));
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL_STATUSES, true);
    }

    public function refundableAmount(): int
    {
        return max(0, (int) $this->amount - (int) $this->refunded_amount);
    }

    /** Record every status change; called inside the locking DB transaction. */
    public function moveTo(string $status, string $source, ?string $note = null, ?array $providerResponse = null, ?int $actorId = null): void
    {
        $from = $this->status;
        $this->status = $status;
        $this->save();
        $this->histories()->create([
            'from_status' => $from,
            'to_status' => $status,
            'source' => $source,
            'note' => $note,
            'provider_response' => $providerResponse,
            'actor_id' => $actorId,
        ]);
    }
}

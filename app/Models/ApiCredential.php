<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiCredential extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret', 'webhook_secret', 'token_hash'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'ip_whitelist' => 'array',
            'payin_enabled' => 'boolean',
            'payout_enabled' => 'boolean',
            'activated_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    /**
     * Issue a fresh token/secret pair. Newly issued credentials are always "pending" and need admin activation.
     * Returns the plaintext token + secrets ONCE; only hashes / encrypted values are stored.
     */
    public static function issue(User $user, string $environment = 'live'): array
    {
        $keyId = 'mbn_'.$environment.'_'.Str::lower(Str::random(16));
        $token = $keyId.'.'.Str::random(40);
        $secret = Str::random(48);
        $webhookSecret = 'whsec_'.Str::random(40);

        $cred = static::create([
            'user_id' => $user->id,
            'environment' => $environment,
            'key_id' => $keyId,
            'token_hash' => hash('sha256', $token),
            'secret' => $secret,
            'webhook_secret' => $webhookSecret,
            'status' => 'pending',
            'payin_enabled' => false,
            'payout_enabled' => false,
        ]);

        return ['credential' => $cred, 'token' => $token, 'secret' => $secret, 'webhook_secret' => $webhookSecret];
    }

    public static function findByToken(string $token): ?self
    {
        return static::where('token_hash', hash('sha256', $token))->first();
    }

    public function ipAllowed(?string $ip): bool
    {
        $list = $this->ip_whitelist ?? [];
        return $ip !== null && in_array($ip, $list, true);
    }
}

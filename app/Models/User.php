<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable, SoftDeletes;

    public const SUPER_ADMIN = 'super_admin';
    public const SUB_ADMIN = 'sub_admin';
    public const MERCHANT = 'merchant';
    public const PARTNER = 'partner';

    protected $guarded = ['id', 'password', 'two_factor_secret'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'address' => 'array',
            'branding' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function role(): BelongsTo { return $this->belongsTo(Role::class); }
    public function parent(): BelongsTo { return $this->belongsTo(User::class, 'parent_id'); }
    public function children(): HasMany { return $this->hasMany(User::class, 'parent_id'); }
    public function pricingPlan(): BelongsTo { return $this->belongsTo(PricingPlan::class); }
    public function services(): HasMany { return $this->hasMany(MerchantService::class); }
    public function apiCredentials(): HasMany { return $this->hasMany(ApiCredential::class); }
    public function kycDocuments(): HasMany { return $this->hasMany(KycDocument::class); }
    public function bankAccounts(): HasMany { return $this->hasMany(BankAccount::class); }
    public function transactions(): HasMany { return $this->hasMany(Transaction::class); }
    public function ledgerAccounts(): HasMany { return $this->hasMany(LedgerAccount::class); }
    public function statusLogs(): HasMany { return $this->hasMany(AccountStatusLog::class); }

    public function isSuperAdmin(): bool { return $this->type === self::SUPER_ADMIN; }
    public function isAdmin(): bool { return in_array($this->type, [self::SUPER_ADMIN, self::SUB_ADMIN], true); }
    public function isMerchant(): bool { return $this->type === self::MERCHANT; }
    public function isPartner(): bool { return $this->type === self::PARTNER; }
    public function isActive(): bool { return $this->status === 'active'; }
    public function isKycApproved(): bool { return $this->kyc_status === 'approved'; }

    /** Super admin implicitly holds every permission. */
    public function hasPermission(string $key): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        if (! $this->role) {
            return false;
        }
        return $this->role->permissions->contains('key', $key);
    }

    public function permissionKeys(): array
    {
        if ($this->isSuperAdmin()) {
            return ['*'];
        }
        return $this->role?->permissions->pluck('key')->all() ?? [];
    }

    public static function nextUserCode(): string
    {
        $max = static::withTrashed()->max('user_code');
        return (string) max(900001, ((int) $max) + 1);
    }
}

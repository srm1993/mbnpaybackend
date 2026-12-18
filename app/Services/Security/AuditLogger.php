<?php

namespace App\Services\Security;

use App\Models\AccountStatusLog;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\Eloquent\Model;

class AuditLogger
{
    public function log(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $reason = null, ?User $actor = null): AuditLog
    {
        $req = request();
        return AuditLog::create([
            'actor_id' => ($actor ?? auth()->user())?->id,
            'action' => $action,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'ip' => $req?->ip(),
            'user_agent' => mb_substr((string) $req?->userAgent(), 0, 250),
        ]);
    }

    /** Change status / kyc_status / risk_level with a mandatory reason and history row. */
    public function changeUserField(User $user, string $field, string $to, string $reason, ?User $actor = null): User
    {
        if (trim($reason) === '') {
            throw ApiError::make('REASON_REQUIRED', 'A reason is required for this change.', 422);
        }
        $from = $user->{$field};
        if ($from === $to) {
            return $user;
        }
        $user->{$field} = $to;
        $user->save();

        AccountStatusLog::create([
            'user_id' => $user->id,
            'field' => $field,
            'from_value' => $from,
            'to_value' => $to,
            'reason' => $reason,
            'actor_id' => ($actor ?? auth()->user())?->id,
        ]);
        $this->log("user.{$field}.changed", $user, [$field => $from], [$field => $to], $reason, $actor);

        // Blocking / suspending kills dashboard sessions and stops API keys from working immediately.
        if ($field === 'status' && in_array($to, ['blocked', 'suspended'], true)) {
            $user->tokens()->delete();
        }
        return $user;
    }
}

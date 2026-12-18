<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiCredential;
use App\Models\ApiRequestLog;
use App\Models\User;
use App\Services\Security\AuditLogger;
use Illuminate\Http\Request;

/**
 * API credentials: generated inactive, activated by an authorised admin, with separate Pay-in and
 * Payout switches. Plain token/secret are returned exactly once on generate / rotate.
 */
class ApiCredentialController extends Controller
{
    public function index(Request $request)
    {
        $q = ApiCredential::with('user:id,name,user_code,type,status')->orderByDesc('id');
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        if ($request->filled('user_id')) {
            $q->where('user_id', $request->user_id);
        }
        return $this->paged($q, $request);
    }

    public function generate(Request $request, User $user, AuditLogger $audit)
    {
        abort_if($user->isAdmin(), 404);
        $env = $request->validate(['environment' => 'nullable|in:live,sandbox'])['environment'] ?? 'live';
        $issued = ApiCredential::issue($user, $env);
        $audit->log('api_credential.generated', $issued['credential'], null, ['environment' => $env]);
        return $this->ok([
            'credential' => $issued['credential'],
            'token' => $issued['token'],
            'secret' => $issued['secret'],
            'webhook_secret' => $issued['webhook_secret'],
            'notice' => 'Shown once. Credentials stay inactive until activated.',
        ], 'Credentials generated', 201);
    }

    /** Toggle status and the per-direction switches. */
    public function update(Request $request, ApiCredential $credential, AuditLogger $audit)
    {
        $data = $request->validate([
            'status' => 'sometimes|in:active,suspended,revoked',
            'payin_enabled' => 'sometimes|boolean',
            'payout_enabled' => 'sometimes|boolean',
            'ip_whitelist' => 'sometimes|array|max:20',
            'ip_whitelist.*' => 'ip',
            'rate_limit_per_minute' => 'sometimes|integer|min:1|max:6000',
            'reason' => 'required|string|min:3',
        ]);
        if ($credential->status === 'revoked') {
            return response()->json(['status' => 'failed', 'error_code' => 'REVOKED', 'message' => 'Revoked credentials cannot be changed. Generate new ones.'], 422);
        }
        $before = $credential->only(['status', 'payin_enabled', 'payout_enabled', 'ip_whitelist', 'rate_limit_per_minute']);
        $credential->fill(collect($data)->except('reason')->all());
        if (($data['status'] ?? null) === 'active' && ! $credential->activated_at) {
            $credential->activated_by = $request->user()->id;
            $credential->activated_at = now();
        }
        $credential->save();
        $audit->log('api_credential.updated', $credential, $before, collect($data)->except('reason')->all(), $data['reason']);
        return $this->ok($credential);
    }

    /** Rotate: issue new pair (pending) and revoke the old one. */
    public function rotate(Request $request, ApiCredential $credential, AuditLogger $audit)
    {
        $request->validate(['reason' => 'required|string|min:3']);
        $issued = ApiCredential::issue($credential->user, $credential->environment);
        $new = $issued['credential'];
        $new->fill($credential->only(['ip_whitelist', 'payin_webhook_url', 'payout_webhook_url', 'rate_limit_per_minute', 'payin_enabled', 'payout_enabled']));
        // Keep the service running if the old pair was active: the new pair inherits activation.
        if ($credential->status === 'active') {
            $new->fill(['status' => 'active', 'activated_by' => $request->user()->id, 'activated_at' => now()]);
        }
        $new->save();
        $credential->update(['status' => 'revoked']);
        $audit->log('api_credential.rotated', $new, ['old_id' => $credential->id], ['new_id' => $new->id], $request->reason);
        return $this->ok(['credential' => $new, 'token' => $issued['token'], 'secret' => $issued['secret'], 'webhook_secret' => $issued['webhook_secret']]);
    }

    public function logs(Request $request)
    {
        $q = ApiRequestLog::with('user:id,name,user_code')->orderByDesc('id');
        foreach (['user_id', 'status_code', 'error_code'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, $request->input($f));
            }
        }
        return $this->paged($q, $request);
    }
}

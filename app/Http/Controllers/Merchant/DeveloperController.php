<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\ApiCredential;
use App\Models\ApiRequestLog;
use App\Models\WebhookDelivery;
use App\Services\Security\RequestSigner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** API keys & webhooks page of the developer zone. */
class DeveloperController extends Controller
{
    public function index(Request $request)
    {
        $creds = ApiCredential::where('user_id', $request->user()->id)->where('status', '!=', 'revoked')->orderByDesc('id')->get();
        return $this->ok([
            'credentials' => $creds,
            'api_base' => config('mbnpay.api_base'),
            'server_ip_hint' => $request->ip(),
            'payouts_live' => (bool) config('mbnpay.payouts_enabled'),
        ]);
    }

    /** Merchant asks for keys. Generated keys stay pending until an admin activates them. */
    public function requestKeys(Request $request)
    {
        $request->validate(['password' => 'required|string', 'environment' => 'nullable|in:live,sandbox']);
        if (! Hash::check($request->password, $request->user()->password)) {
            return response()->json(['status' => 'failed', 'error_code' => 'INVALID_PASSWORD', 'message' => 'Password is incorrect.'], 422);
        }
        $env = $request->input('environment', 'live');
        $old = ApiCredential::where('user_id', $request->user()->id)->where('environment', $env)->whereIn('status', ['pending', 'active', 'suspended'])->get();
        $issued = ApiCredential::issue($request->user(), $env);
        // Keep merchant settings on the new pair; old pair stops immediately (shown in UI warning).
        if ($prev = $old->first()) {
            $issued['credential']->fill($prev->only(['ip_whitelist', 'payin_webhook_url', 'payout_webhook_url']))->save();
        }
        $old->each->update(['status' => 'revoked']);
        return $this->ok([
            'credential' => $issued['credential'],
            'token' => $issued['token'],
            'secret' => $issued['secret'],
            'webhook_secret' => $issued['webhook_secret'],
            'notice' => 'Copy these now - they are shown only once. Keys are inactive until MBNPAY activates them.',
        ], 'Keys generated', 201);
    }

    public function updateSettings(Request $request, ApiCredential $credential)
    {
        abort_unless($credential->user_id === $request->user()->id, 404);
        $data = $request->validate([
            'payin_webhook_url' => 'nullable|url:https|max:255',
            'payout_webhook_url' => 'nullable|url:https|max:255',
            'ip_whitelist' => 'sometimes|array|max:10',
            'ip_whitelist.*' => 'ip',
        ]);
        $credential->fill($data)->save();
        return $this->ok($credential, 'Saved');
    }

    public function testWebhook(Request $request, ApiCredential $credential)
    {
        abort_unless($credential->user_id === $request->user()->id, 404);
        $url = $credential->payin_webhook_url;
        if (! $url) {
            return response()->json(['status' => 'failed', 'message' => 'Set a pay-in webhook URL first.'], 422);
        }
        $body = json_encode(['type' => 'payin', 'event' => 'payin.test', 'status' => 'Credit', 'order_id' => 'TEST'.Str::upper(Str::random(6)), 'amount' => 1.00, 'utr' => '000000000000', 'test' => true]);
        $ts = (string) time();
        try {
            $res = Http::timeout(10)->withHeaders([
                'X-Webhook-Id' => (string) Str::uuid(), 'X-Webhook-Event' => 'payin.test', 'X-Webhook-Timestamp' => $ts,
                'X-Webhook-Signature' => 'sha256='.RequestSigner::sign((string) $credential->webhook_secret, $ts, $body), 'X-Api-Version' => 'v1',
            ])->withBody($body, 'application/json')->post($url);
            return $this->ok(['http_status' => $res->status(), 'body' => mb_substr($res->body(), 0, 500)]);
        } catch (\Throwable $e) {
            return $this->ok(['http_status' => null, 'error' => $e->getMessage()]);
        }
    }

    public function apiLogs(Request $request)
    {
        return $this->paged(ApiRequestLog::where('user_id', $request->user()->id)->orderByDesc('id'), $request);
    }

    public function webhookLogs(Request $request)
    {
        return $this->paged(WebhookDelivery::where('user_id', $request->user()->id)->orderByDesc('id'), $request);
    }
}

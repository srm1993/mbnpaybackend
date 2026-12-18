<?php

namespace App\Http\Middleware;

use App\Models\ApiCredential;
use App\Models\ApiRequestLog;
use App\Services\Security\RequestSigner;
use App\Support\ApiError;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Merchant/partner server-to-server API authentication:
 *   Authorization: Bearer <api token>
 *   X-Timestamp:   unix seconds (must be within tolerance)
 *   X-Signature:   hex(HMAC_SHA256(api_secret, X-Timestamp + "." + raw_body))
 * Each signature is accepted once (replay protection). Source IP must be whitelisted.
 */
class VerifyApiSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $cred = null;
        try {
            $token = $request->bearerToken();
            if (! $token || ! ($cred = ApiCredential::with('user.parent')->firstWhere('token_hash', hash('sha256', $token)))) {
                throw ApiError::make('UNAUTHORIZED', 'API token is missing or wrong.', 401);
            }
            if ($cred->status !== 'active') {
                throw ApiError::make('UNAUTHORIZED', 'API credentials are '.$cred->status.'.', 401);
            }

            $ts = (string) $request->header('X-Timestamp');
            $sig = (string) $request->header('X-Signature');
            if ($ts === '' || $sig === '') {
                throw ApiError::make('SIGNATURE_MISSING', 'X-Timestamp or X-Signature header not sent.', 401);
            }
            if (! RequestSigner::timestampFresh($ts, config('mbnpay.signature_tolerance'))) {
                throw ApiError::make('TIMESTAMP_EXPIRED', 'Timestamp malformed or more than 5 minutes from server time.', 401);
            }
            if (! RequestSigner::verify($cred->secret, $ts, $request->getContent(), $sig)) {
                throw ApiError::make('SIGNATURE_INVALID', 'Signature does not match the body (check the secret and that you signed the exact body you sent).', 401);
            }
            try {
                DB::table('api_nonces')->insert(['signature' => strtolower(preg_replace('/^sha256=/', '', $sig)), 'created_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                throw ApiError::make('REQUEST_REPLAYED', 'This signed request was already used.', 401);
            }
            if (! $cred->ipAllowed($request->ip())) {
                throw ApiError::make('IP_NOT_WHITELISTED', 'Request came from an IP that is not whitelisted: '.$request->ip(), 403);
            }
            $key = 'api:'.$cred->id;
            if (RateLimiter::tooManyAttempts($key, $cred->rate_limit_per_minute)) {
                throw ApiError::make('RATE_LIMITED', 'Too many requests. Slow down.', 429);
            }
            RateLimiter::hit($key, 60);

            $cred->forceFill(['last_used_at' => now()])->saveQuietly();
            $request->attributes->set('api_credential', $cred);
            $request->setUserResolver(fn () => $cred->user);

            $response = $next($request);
        } catch (ApiError $e) {
            $response = $e->toResponse();
        }

        ApiRequestLog::create([
            'user_id' => $cred?->user_id,
            'method' => $request->method(),
            'path' => mb_substr($request->path(), 0, 250),
            'status_code' => $response->getStatusCode(),
            'error_code' => json_decode((string) $response->getContent(), true)['error_code'] ?? null,
            'ip' => $request->ip(),
            'request' => $request->except(['payee_account']),
            'response' => json_decode((string) $response->getContent(), true),
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
        ]);

        return $response;
    }
}

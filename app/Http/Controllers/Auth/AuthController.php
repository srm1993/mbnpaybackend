<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Security\AuditLogger;
use App\Support\ApiError;
use App\Support\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    public function login(Request $request, AuditLogger $audit)
    {
        $data = $request->validate([
            'login' => 'required|string',       // email or mobile
            'password' => 'required|string',
            'otp' => 'nullable|string',
        ]);

        $user = User::with('role.permissions')
            ->where('email', $data['login'])->orWhere('mobile', $data['login'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ApiError::make('INVALID_CREDENTIALS', 'Email/mobile or password is incorrect.', 401);
        }
        if ($user->status === 'blocked') {
            throw ApiError::make('ACCOUNT_BLOCKED', 'This account is blocked. Contact support.', 403);
        }
        if ($user->isAdmin() && $user->status !== 'active') {
            throw ApiError::make('ACCOUNT_INACTIVE', 'This admin account is not active.', 403);
        }
        if ($user->two_factor_confirmed_at) {
            if (empty($data['otp'])) {
                return response()->json(['status' => 'otp_required', 'message' => 'Enter the 6-digit code from your authenticator app.'], 200);
            }
            if (! Totp::verify($user->two_factor_secret, $data['otp'])) {
                throw ApiError::make('INVALID_OTP', 'The authentication code is incorrect.', 401);
            }
        }

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        $audit->log('auth.login', $user, null, null, null, $user);

        // Dashboard tokens expire in 12 hours.
        $token = $user->createToken('dashboard', ['*'], now()->addHours(12))->plainTextToken;
        return $this->ok(['token' => $token, 'user' => $this->profile($user)]);
    }

    public function me(Request $request)
    {
        return $this->ok($this->profile($request->user()->load('role.permissions')));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        return $this->ok(null, 'Signed out');
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|current_password:sanctum',
            'password' => ['required', 'confirmed', Password::min(10)->mixedCase()->numbers()->symbols()],
        ]);
        $user = $request->user();
        $user->password = $data['password'];
        $user->save();
        // Sign out every other session.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();
        return $this->ok(null, 'Password changed');
    }

    public function setupTwoFactor(Request $request)
    {
        $user = $request->user();
        $secret = Totp::generateSecret();
        $user->two_factor_secret = $secret;
        $user->two_factor_confirmed_at = null;
        $user->save();
        return $this->ok(['secret' => $secret, 'otpauth_url' => Totp::uri($secret, $user->email)]);
    }

    public function confirmTwoFactor(Request $request)
    {
        $request->validate(['otp' => 'required|string']);
        $user = $request->user();
        if (! $user->two_factor_secret || ! Totp::verify($user->two_factor_secret, $request->otp)) {
            throw ApiError::make('INVALID_OTP', 'Code did not match. Try again.', 422);
        }
        $user->two_factor_confirmed_at = now();
        $user->save();
        return $this->ok(null, 'Two-factor authentication enabled');
    }

    private function profile(User $u): array
    {
        return [
            'id' => $u->id,
            'user_code' => $u->user_code,
            'name' => $u->name,
            'business_name' => $u->business_name,
            'email' => $u->email,
            'mobile' => $u->mobile,
            'type' => $u->type,
            'partner_tier' => $u->partner_tier,
            'status' => $u->status,
            'kyc_status' => $u->kyc_status,
            'role' => $u->role?->name,
            'permissions' => $u->permissionKeys(),
            'two_factor' => (bool) $u->two_factor_confirmed_at,
            'branding' => $u->isPartner() ? $u->branding : $u->parent?->branding,
        ];
    }
}

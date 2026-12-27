<?php

namespace App\Staff\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PragmaRX\Google2FA\Google2FA;

class MfaChallengeController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 300;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->session()->get('mfa.pending_user_id') === null) {
            return redirect('/login');
        }

        return Inertia::render('Auth/MfaChallenge');
    }

    public function store(Request $request): RedirectResponse
    {
        $pendingId = $request->session()->get('mfa.pending_user_id');

        if ($pendingId === null) {
            return redirect('/login');
        }

        $data = $request->validate(['code' => ['required', 'string']]);

        $ipKey = 'staff-mfa|'.$request->ip();
        $userKey = 'staff-mfa-user|'.$pendingId;

        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts($userKey, self::MAX_ATTEMPTS)) {
            AuditLogger::record('staff.mfa.throttled', null);

            throw ValidationException::withMessages([
                'code' => __('auth.throttle', [
                    'seconds' => max(RateLimiter::availableIn($ipKey), RateLimiter::availableIn($userKey)),
                ]),
            ]);
        }

        $user = User::findOrFail($pendingId);

        if (! $this->accepts($user, $data['code'])) {
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);
            RateLimiter::hit($userKey, self::DECAY_SECONDS);
            AuditLogger::record('staff.mfa.failed', $user);

            throw ValidationException::withMessages(['code' => __('auth.mfa_invalid')]);
        }

        RateLimiter::clear($ipKey);
        RateLimiter::clear($userKey);
        $request->session()->forget('mfa.pending_user_id');
        $remember = (bool) $request->session()->pull('mfa.remember', false);

        Auth::guard('staff')->login($user, $remember);
        $request->session()->regenerate();
        AuditLogger::record('staff.login.succeeded', $user, ['method' => 'totp']);

        return redirect()->intended('/');
    }

    private function accepts(User $user, string $code): bool
    {
        if ($this->google2fa->verifyKey((string) $user->mfa_secret, $code)) {
            // Parallel Playwright workers share the one seeded e2e-mfa account.
            if (config('app.e2e_now') !== null && ! app()->isProduction()) {
                return true;
            }

            return Cache::add("staff-mfa-used:{$user->id}:".hash('sha256', trim($code)), true, 90);
        }

        $consumed = DB::transaction(function () use ($user, $code): bool {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $stored = $locked->mfa_recovery_codes ?? [];

            $remaining = collect($stored)
                ->reject(fn (string $candidate) => hash_equals($candidate, $code));

            if ($remaining->count() === count($stored)) {
                return false;
            }

            $locked->forceFill(['mfa_recovery_codes' => $remaining->values()->all()])->save();

            return true;
        });

        if (! $consumed) {
            return false;
        }

        $user->refresh();
        AuditLogger::record('staff.mfa.recovery_code_used', $user);

        return true;
    }
}

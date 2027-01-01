<?php

namespace App\Staff\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The per-account half of the sign-in limits. Anyone can fill an account's
 * counter, so a device that has signed in before is counted on its own and a
 * stranger cannot lock the owner out of it.
 */
class LoginThrottle
{
    /** @var array{int, int} attempts, seconds */
    public const PASSWORD = [10, 900];

    /** Six digits and a known password: fewer tries than for the password itself. */
    public const SECOND_FACTOR = [10, 3600];

    private const DEVICE = [5, 300];

    private const DEVICE_DAYS = 400;

    /**
     * Counts this attempt and returns the seconds to wait once it is one too
     * many. Counted before the check, or parallel requests all pass it.
     *
     * @param  array{int, int}  $limit
     */
    public static function attempt(Request $request, string $bucket, string $email, ?User $user, array $limit): ?int
    {
        [$key, [$max, $decay]] = self::counter($request, $bucket, $email, $user, $limit);

        return RateLimiter::hit($key, $decay) > $max ? RateLimiter::availableIn($key) : null;
    }

    public static function clear(Request $request, string $bucket, string $email, ?User $user): void
    {
        RateLimiter::clear(self::counter($request, $bucket, $email, $user, self::PASSWORD)[0]);
    }

    /** A reset proves the inbox: nothing counted before it applies to the new password. */
    public static function forget(User $user): void
    {
        foreach (['password', 'second-factor'] as $bucket) {
            RateLimiter::clear(self::accountKey($bucket, $user->email));
            RateLimiter::clear(self::deviceKey($bucket, $user));
        }
    }

    public static function trustDevice(User $user): void
    {
        Cookie::queue(cookie(self::cookieName($user), $user->credentialStamp(), self::DEVICE_DAYS * 24 * 60));
    }

    /**
     * @param  array{int, int}  $limit
     * @return array{string, array{int, int}}
     */
    private static function counter(Request $request, string $bucket, string $email, ?User $user, array $limit): array
    {
        $known = $user !== null && hash_equals($user->credentialStamp(), (string) $request->cookie(self::cookieName($user)));

        return $known
            ? [self::deviceKey($bucket, $user), self::DEVICE]
            : [self::accountKey($bucket, $email), $limit];
    }

    private static function deviceKey(string $bucket, User $user): string
    {
        return "staff-{$bucket}-device|{$user->id}";
    }

    private static function accountKey(string $bucket, string $email): string
    {
        return "staff-{$bucket}-account|".sha1(mb_strtolower(trim($email)));
    }

    private static function cookieName(User $user): string
    {
        return 'staff_device_'.$user->public_id;
    }
}

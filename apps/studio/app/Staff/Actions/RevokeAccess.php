<?php

namespace App\Staff\Actions;

use App\Models\User;
use App\Models\UserEmailChange;
use App\Portal\Models\ClientAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Everything a device that knew the old password can still hold. Studio
 * ApiTokens stay: they are integrations, revoked one by one.
 */
class RevokeAccess
{
    public function __invoke(User $user, ?string $keepSessionId = null): void
    {
        $user->forceFill([
            'remember_token' => Str::random(60),
            'carddav_secret' => null,
            'telegram_chat_id' => null,
            'telegram_username' => null,
            'telegram_link_token' => null,
            'telegram_link_expires_at' => null,
        ])->save();
        $user->tokens()->delete();

        DB::table(config('session.table'))
            ->whereIn('id', self::staffSessions($user)->pluck('id')->reject($keepSessionId)->all())
            ->delete();

        UserEmailChange::query()->live()->where('user_id', $user->id)->update(['consumed_at' => now()]);
        Password::broker()->deleteToken($user);
        // Open preview links; a preview already open ends by its stamp (EnsurePortalSessionLifecycle).
        ClientAccess::query()->live()->where('preview_by_id', $user->id)->update(['expires_at' => now()]);
    }

    /**
     * Portal and gallery sessions share this table and their user_id is a
     * contact id, which can equal a staff id — the staff login key in the
     * payload is what tells them apart.
     */
    public static function staffSessions(User $user): Collection
    {
        $guardKey = Auth::guard('staff')->getName();

        return DB::table(config('session.table'))
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get()
            ->filter(fn (object $row) => str_contains((string) base64_decode($row->payload), $guardKey))
            ->values();
    }
}

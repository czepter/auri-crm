<?php

namespace App\Staff\Actions;

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChangeStaffRole
{
    /**
     * Updates a staff member's role inside a deterministic row lock so
     * concurrent requests can neither act after losing ManageStaff nor leave
     * the studio without an Admin. Returns whether the target was promoted to Admin.
     */
    public function __invoke(User $user, StaffRole $newRole, ?User $actor = null): bool
    {
        $promotedToAdmin = false;

        DB::transaction(function () use ($actor, $user, $newRole, &$promotedToAdmin): void {
            $keys = $actor !== null ? [$actor->id, $user->id] : [$user->id];

            $locked = User::query()
                ->where(fn ($query) => $query
                    ->whereKey($keys)
                    ->orWhere('role', StaffRole::Admin->value))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedActor = $actor !== null ? $locked->get($actor->id) : null;
            $lockedTarget = $locked->get($user->id);

            if ($actor !== null) {
                abort_unless($lockedActor !== null && $lockedActor->role->allows(Capability::ManageStaff), 403);
            }

            abort_unless($lockedTarget !== null, 404);

            $previous = $lockedTarget->role;

            if ($previous === $newRole) {
                return;
            }

            if ($previous === StaffRole::Admin && $newRole !== StaffRole::Admin) {
                $remainingAdmins = $locked
                    ->filter(fn (User $candidate) => ! $candidate->is($lockedTarget) && $candidate->role === StaffRole::Admin)
                    ->count();

                if ($remainingAdmins < 1) {
                    throw ValidationException::withMessages([
                        'role' => 'Mindestens ein Admin muss im Studio bleiben.',
                    ]);
                }
            }

            User::withoutRoleChangeAudit(fn () => $lockedTarget->update(['role' => $newRole]));
            $lockedTarget->tokens()->delete();
            $promotedToAdmin = $previous !== StaffRole::Admin && $newRole === StaffRole::Admin;

            AuditLogger::record(
                event: 'staff.role_changed',
                actor: $lockedActor,
                context: ['from' => $previous->value, 'to' => $newRole->value],
                subject: $lockedTarget->public_id,
            );
        });

        return $promotedToAdmin;
    }
}

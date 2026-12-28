<?php

namespace App\Staff\Http\Controllers;

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffRoleController extends Controller
{
    public function update(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user('staff');

        abort_unless($actor?->can(Capability::ManageStaff->value) ?? false, 403);
        abort_if($user->is($actor), 403);

        $validated = $request->validate([
            'role' => ['required', Rule::enum(StaffRole::class)],
        ]);

        $newRole = StaffRole::from($validated['role']);

        DB::transaction(function () use ($actor, $user, $newRole): void {
            // Lock actor, target and every admin in deterministic id order so
            // concurrent tabs cannot demote the last admin or act after losing ManageStaff.
            $locked = User::query()
                ->where(fn ($query) => $query
                    ->whereKey([$actor->id, $user->id])
                    ->orWhere('role', StaffRole::Admin->value))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedActor = $locked->get($actor->id);
            $lockedTarget = $locked->get($user->id);

            abort_unless($lockedActor !== null && $lockedActor->role->allows(Capability::ManageStaff), 403);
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

            $lockedTarget->update(['role' => $newRole]);
            $lockedTarget->tokens()->where('name', 'mcp')->delete();

            AuditLogger::record(
                event: 'staff.role_changed',
                actor: $lockedActor,
                context: ['from' => $previous->value, 'to' => $newRole->value],
                subject: $lockedTarget->public_id,
            );
        });

        return back();
    }
}

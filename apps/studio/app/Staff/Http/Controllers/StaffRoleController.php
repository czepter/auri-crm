<?php

namespace App\Staff\Http\Controllers;

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Staff\Actions\ChangeStaffRole;
use App\Staff\Notifications\StaffAdminGranted;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffRoleController extends Controller
{
    public function update(
        Request $request,
        User $user,
        ChangeStaffRole $changeRole,
        NotificationService $notifications,
    ): RedirectResponse {
        $actor = $request->user('staff');

        abort_unless($actor?->can(Capability::ManageStaff->value) ?? false, 403);
        abort_if($user->is($actor), 403);

        $validated = $request->validate([
            'role' => ['required', Rule::enum(StaffRole::class)],
            'current_password' => Rule::when(
                $request->input('role') === StaffRole::Admin->value,
                ['required', 'current_password:staff'],
                ['nullable', 'string'],
            ),
        ]);

        $promotedToAdmin = $changeRole($user, StaffRole::from($validated['role']), $actor);

        if ($promotedToAdmin) {
            $actor->refresh();
            $user->refresh();

            foreach ([$actor, $user] as $recipient) {
                $notifications->send($recipient, new StaffAdminGranted($actor, $user));
            }
        }

        return back();
    }
}

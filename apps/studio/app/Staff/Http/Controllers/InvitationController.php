<?php

namespace App\Staff\Http\Controllers;

use App\Enums\Capability;
use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Notifications\NotificationService;
use App\Staff\Notifications\StaffInvited;
use App\Support\AuditLogger;
use App\Support\LiveUpdate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class InvitationController extends Controller
{
    /** The studio's people, and who is still pending. */
    public function index(): Response
    {
        $this->authorizeStaffManagement();

        $viewer = auth('staff')->user();
        $expiringCutoff = now()->addHours(48);
        $pending = StaffInvitation::query()->pending()->orderBy('email')->get();

        return Inertia::render('Staff/Index', [
            'staff' => LiveUpdate::live(User::query()->orderBy('name')->get()->map(fn (User $user) => [
                'id' => $user->public_id,
                'isSelf' => $user->is($viewer),
                'transferable' => $viewer->role === StaffRole::Admin && ! $user->is($viewer),
                'canChangeRole' => $viewer->can(Capability::ManageStaff->value) && ! $user->is($viewer),
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                'roleLabel' => $user->role->label(),
                'mfaConfirmed' => $user->hasConfirmedMfa(),
            ])),
            'invitations' => LiveUpdate::live($pending
                ->map(fn (StaffInvitation $invitation) => [
                    'id' => $invitation->public_id,
                    'email' => $invitation->email,
                    'name' => $invitation->name,
                    'role' => $invitation->role->value,
                    'roleLabel' => $invitation->role->label(),
                    'expiresOn' => $invitation->expires_at->format('Y-m-d'),
                    'expiresSoon' => $invitation->expires_at->lte($expiringCutoff),
                    'deliveryFailed' => $invitation->delivery_failed_at !== null,
                ])),
            'expiringInvitationCount' => LiveUpdate::live($pending
                ->filter(fn (StaffInvitation $invitation) => $invitation->expires_at->lte($expiringCutoff))
                ->count()),
            'roles' => collect(StaffRole::cases())
                ->map(fn (StaffRole $role) => [
                    'value' => $role->value,
                    'label' => $role->label(),
                    'capabilities' => array_map(fn (Capability $capability) => $capability->value, $role->capabilities()),
                ])
                ->all(),
            'capabilities' => collect(Capability::cases())
                ->map(fn (Capability $capability) => ['value' => $capability->value, 'label' => $capability->label()])
                ->all(),
        ]);
    }

    public function store(Request $request, NotificationService $notifications): RedirectResponse
    {
        $this->authorizeStaffManagement();

        $validated = $request->validate([
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('users', 'email')->where('tenant_id', config('tenancy.tenant_id')),
            ],
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::enum(StaffRole::class)],
            'current_password' => Rule::when(
                $request->input('role') === StaffRole::Admin->value,
                ['required', 'current_password:staff'],
                ['nullable', 'string'],
            ),
        ]);

        // The raw token exists here and in the link, and nowhere else.
        $token = bin2hex(random_bytes(32));

        // updateOrCreate on the address: re-inviting replaces the live
        // invitation rather than leaving an older link that still opens.
        $invitation = StaffInvitation::updateOrCreate(
            ['email' => $validated['email']],
            [
                'name' => $validated['name'],
                'role' => $validated['role'],
                'token_hash' => StaffInvitation::hash($token),
                'expires_at' => now()->addDays(StaffInvitation::VALID_FOR_DAYS),
                'invited_by_id' => auth('staff')->id(),
                'accepted_at' => null,
                'delivery_failed_at' => null,
            ],
        );

        // E-07: every send in this app goes through NotificationService —
        // see its own docblock. StaffInvited names only ['mail'] in via(),
        // so this still leaves exactly one email, same as ->notify() did.
        $notifications->send(
            Notification::route('mail', $invitation->email),
            new StaffInvited($invitation, url("/einladung/{$token}")),
        );

        // The token is deliberately absent from the audit row: an audit log
        // that records live credentials is a second place to steal them from.
        AuditLogger::record(
            event: 'staff.invited',
            actor: auth('staff')->user(),
            context: ['email' => $invitation->email, 'role' => $invitation->role->value],
            subject: $invitation->public_id,
        );

        return back();
    }

    public function resend(StaffInvitation $invitation, NotificationService $notifications): RedirectResponse
    {
        $this->authorizeStaffManagement();
        abort_unless($invitation->isPending(), 404);

        $token = $this->rotateToken($invitation, [
            'expires_at' => now()->addDays(StaffInvitation::VALID_FOR_DAYS),
            'delivery_failed_at' => null,
        ]);

        $notifications->send(
            Notification::route('mail', $invitation->email),
            new StaffInvited($invitation, url("/einladung/{$token}")),
        );

        AuditLogger::record('staff.invitation_resent', auth('staff')->user(), [], $invitation->public_id);

        return back();
    }

    public function link(Request $request, StaffInvitation $invitation): RedirectResponse
    {
        $this->authorizeStaffManagement();
        abort_unless($invitation->isPending(), 404);

        if ($invitation->role === StaffRole::Admin) {
            $request->validate(['current_password' => ['required', 'current_password:staff']]);
        }

        $token = $this->rotateToken($invitation);

        AuditLogger::record('staff.invitation_link_issued', auth('staff')->user(), [], $invitation->public_id);

        return back()->with('secret', url("/einladung/{$token}"));
    }

    public function destroy(StaffInvitation $invitation): RedirectResponse
    {
        $this->authorizeStaffManagement();

        $invitation->delete();

        AuditLogger::record('staff.invitation_revoked', auth('staff')->user(), [], $invitation->public_id);

        return back();
    }

    /** The invited person's screen. Reached with the token, by someone with no account yet. */
    public function create(string $token): Response|RedirectResponse
    {
        $invitation = StaffInvitation::forToken($token);

        if ($invitation === null) {
            return redirect('/login')->with('status', __('auth.invitation_invalid'));
        }

        return Inertia::render('Auth/AcceptInvitation', [
            'name' => $invitation->name,
            'email' => $invitation->email,
            'roleLabel' => $invitation->role->label(),
            'token' => $token,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = StaffInvitation::forToken($token);

        if ($invitation === null) {
            return redirect('/login')->with('status', __('auth.invitation_invalid'));
        }

        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = $invitation->accept($validated['password']);

        Auth::guard('staff')->login($user);
        $request->session()->regenerate();

        AuditLogger::record('staff.invitation_accepted', $user, [], $invitation->public_id);

        // MFA is opt-in (see RequireStudioOnboarding's own doc comment for
        // the one gate that still runs here) — an invited user lands on the
        // dashboard directly and enrolls later from /auth/mfa/enroll if they
        // choose to.
        return redirect('/');
    }

    /** A hash cannot be turned back into a link, so a new link means a new token. */
    private function rotateToken(StaffInvitation $invitation, array $attributes = []): string
    {
        $token = bin2hex(random_bytes(32));

        $invitation->update([...$attributes, 'token_hash' => StaffInvitation::hash($token)]);

        return $token;
    }

    private function authorizeStaffManagement(): void
    {
        abort_unless(
            auth('staff')->user()?->can(Capability::ManageStaff->value) ?? false,
            403,
        );
    }
}

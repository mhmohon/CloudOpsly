<?php

namespace App\Http\Controllers\Settings;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Mail\TeamInvitation;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The people who share a workspace's servers and sites. Everyone sees their team;
 * owners and admins invite, change roles and remove people. The panel owner can also
 * invite people to workspaces of their own, which nobody else sees into.
 */
class TeamController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $me */
        $me = $request->user();

        return Inertia::render('settings/team', [
            'workspace' => $me->workspace?->only('name', 'primary'),
            'canInviteWorkspace' => $me->isPanelOwner(),
            // The panel owner sees the other workspaces, but not into them.
            'workspaces' => $me->isPanelOwner()
                ? Workspace::query()->whereKeyNot($me->workspace_id)->withCount(['users', 'servers'])->orderBy('name')->get()
                    ->map(fn (Workspace $workspace) => [
                        'id' => $workspace->id,
                        'name' => $workspace->name,
                        'owner' => $workspace->users()->where('role', UserRole::Owner->value)->value('email'),
                        'members' => $workspace->users_count,
                        'servers' => $workspace->servers_count,
                        'created' => $workspace->created_at?->diffForHumans(),
                    ])
                : [],
            'members' => User::query()->where('workspace_id', $me->workspace_id)->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 else 2 end")->orderBy('name')->get()
                ->map(fn (User $user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role->value,
                    'is_me' => $user->is($me),
                    'joined' => $user->created_at?->diffForHumans(),
                ]),
            'invitations' => $me->isAdmin()
                ? Invitation::query()->with('inviter')->latest('id')->get()->map(fn (Invitation $invitation) => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'new_workspace' => $invitation->new_workspace,
                    'invited_by' => $invitation->inviter?->name,
                    'expired' => $invitation->isExpired(),
                    'expires' => $invitation->expires_at->diffForHumans(),
                ])
                : [],
            // Shown once, right after inviting, so it can be shared when mail is not set up.
            'inviteLink' => $request->session()->get('invite_link'),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        Gate::authorize('admin');

        $separate = $request->boolean('new_workspace');

        if ($separate) {
            Gate::authorize('panel-owner');
        }

        $input = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => [Rule::requiredIf(! $separate), 'nullable', Rule::enum(UserRole::class)->only(UserRole::assignable())],
        ]);
        $email = Str::lower($input['email']);

        /** @var User $me */
        $me = $request->user();
        $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first(['id', 'workspace_id']);

        if ($existing !== null) {
            throw ValidationException::withMessages(['email' => $existing->workspace_id === $me->workspace_id
                ? 'This person is already on the team.'
                : 'This email already has an account on this panel, in another workspace.']);
        }

        if (Invitation::query()->withoutGlobalScope('workspace')->where('email', $email)->where('workspace_id', '!=', $me->workspace_id)->exists()) {
            throw ValidationException::withMessages(['email' => 'This email is already invited to another workspace.']);
        }

        return $this->send(
            $request,
            $email,
            $separate ? UserRole::Owner : UserRole::from($input['role']),
            $separate ? "Invited {$email} to a workspace of their own." : "Invited {$email}.",
            $separate,
        );
    }

    public function resend(Request $request, Invitation $invitation): RedirectResponse
    {
        Gate::authorize('admin');

        if ($invitation->new_workspace) {
            Gate::authorize('panel-owner');
        }

        return $this->send($request, $invitation->email, $invitation->role, "Sent a new link to {$invitation->email}. The old one no longer works.", $invitation->new_workspace);
    }

    public function revoke(Invitation $invitation): RedirectResponse
    {
        Gate::authorize('admin');

        $invitation->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => "The invitation for {$invitation->email} is cancelled."]);

        return back();
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');
        $this->assertManageable($request, $user, 'change the role of');

        $input = $request->validate([
            'role' => ['required', Rule::enum(UserRole::class)->only(UserRole::assignable())],
        ]);
        $user->forceFill(['role' => $input['role']])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is now {$user->role->label()}."]);

        return back();
    }

    public function remove(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('admin');
        $this->assertManageable($request, $user, 'remove');

        // Their tasks and deployments stay in the activity log, without a name.
        $user->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$user->name} is removed from the team and can no longer log in."]);

        return back();
    }

    private function send(Request $request, string $email, UserRole $role, string $message, bool $newWorkspace = false): RedirectResponse
    {
        /** @var User $me */
        $me = $request->user();
        [$invitation, $token] = Invitation::issue($email, $role, $me, $newWorkspace);
        $url = Invitation::url($token);

        try {
            Mail::to($email)->send(new TeamInvitation($invitation, $url));
        } catch (Throwable $e) {
            Log::warning('Could not email an invitation.', ['email' => $email, 'exception' => $e]);
            $message .= ' The email could not be sent, so share the link yourself.';
        }

        $request->session()->flash('invite_link', ['email' => $email, 'url' => $url]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * The owner stays the owner, and nobody changes or removes themselves here, so the
     * panel can never be left without someone who manages it.
     */
    private function assertManageable(Request $request, User $user, string $action): void
    {
        /** @var User $me */
        $me = $request->user();

        // People in other workspaces are not found from this one.
        abort_if($user->workspace_id !== $me->workspace_id, 404);

        if ($user->isOwner()) {
            abort(403, "You cannot {$action} the owner.");
        }

        if ($user->is($request->user())) {
            abort(403, "You cannot {$action} yourself.");
        }
    }
}

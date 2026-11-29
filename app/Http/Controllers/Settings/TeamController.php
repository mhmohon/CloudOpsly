<?php

namespace App\Http\Controllers\Settings;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Mail\TeamInvitation;
use App\Models\Invitation;
use App\Models\User;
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
 * The people who share the panel's servers and sites. Everyone sees the team;
 * owners and admins invite, change roles and remove people.
 */
class TeamController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $me */
        $me = $request->user();

        return Inertia::render('settings/team', [
            'members' => User::query()->orderByRaw("case role when 'owner' then 0 when 'admin' then 1 else 2 end")->orderBy('name')->get()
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

        $input = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::enum(UserRole::class)->only(UserRole::assignable())],
        ]);
        $email = Str::lower($input['email']);

        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => 'This person is already on the team.']);
        }

        return $this->send($request, $email, UserRole::from($input['role']), "Invited {$email}.");
    }

    public function resend(Request $request, Invitation $invitation): RedirectResponse
    {
        Gate::authorize('admin');

        return $this->send($request, $invitation->email, $invitation->role, "Sent a new link to {$invitation->email}. The old one no longer works.");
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

    private function send(Request $request, string $email, UserRole $role, string $message): RedirectResponse
    {
        /** @var User $me */
        $me = $request->user();
        [$invitation, $token] = Invitation::issue($email, $role, $me);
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
        if ($user->isOwner()) {
            abort(403, "You cannot {$action} the owner.");
        }

        if ($user->is($request->user())) {
            abort(403, "You cannot {$action} yourself.");
        }
    }
}

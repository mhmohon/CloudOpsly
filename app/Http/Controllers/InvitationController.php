<?php

namespace App\Http\Controllers;

use App\Concerns\PasswordValidationRules;
use App\Models\Invitation;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where an invited person chooses their name and password and joins the team, or
 * starts a workspace of their own.
 */
class InvitationController extends Controller
{
    use PasswordValidationRules;

    public function show(string $token): Response
    {
        $invitation = $this->valid($token);

        return Inertia::render('invitations/accept', [
            'token' => $token,
            'email' => $invitation?->email,
            'role' => $invitation?->role->label(),
            'newWorkspace' => $invitation !== null && $invitation->new_workspace,
            'inviter' => $invitation?->inviter?->name,
            'invalid' => $invitation === null,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->valid($token);
        abort_if($invitation === null, 410, 'This invitation has expired or was already used.');

        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => $this->passwordRules(),
        ]);

        $user = DB::transaction(function () use ($invitation, $input) {
            $workspaceId = $invitation->new_workspace
                ? Workspace::query()->create(['name' => "{$input['name']}'s workspace"])->id
                : $invitation->workspace_id;

            $user = User::create(['name' => $input['name'], 'email' => $invitation->email, 'password' => $input['password']]);
            // The link reached them at this address, so it counts as verified.
            $user->forceFill(['role' => $invitation->role, 'workspace_id' => $workspaceId, 'email_verified_at' => now()])->save();
            $invitation->delete();

            return $user;
        });

        Auth::login($user);
        $request->session()->regenerate();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Welcome to '.config('app.name').'.']);

        return to_route('dashboard');
    }

    private function valid(string $token): ?Invitation
    {
        $invitation = Invitation::findByToken($token);

        if ($invitation === null || $invitation->isExpired() || User::query()->where('email', $invitation->email)->exists()) {
            return null;
        }

        return $invitation;
    }
}

<?php

namespace App\Http\Controllers\Settings;

use App\Enums\ServerStatus;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\SshKey;
use App\Servers\SshKeySync;
use App\Ssh\PublicKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Your SSH keys, installed for every server's login user and every site user.
 */
class SshKeyController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/ssh-keys', [
            'keys' => SshKey::query()->orderBy('id')->get()->map(fn (SshKey $key) => [
                'id' => $key->id,
                'name' => $key->name,
                'fingerprint' => $key->fingerprint,
                'type' => strtok($key->public_key, ' '),
                'added' => $key->created_at?->diffForHumans(),
            ]),
            // What each key opens: one login per user, per server.
            'servers' => Server::query()->where('status', ServerStatus::Active)->orderBy('name')->get()
                ->map(fn (Server $server) => [
                    'id' => $server->id,
                    'name' => $server->name,
                    'logins' => array_map(
                        fn (string $user) => 'ssh '.$user.'@'.$server->ip_address.($server->ssh_port !== 22 ? ' -p '.$server->ssh_port : ''),
                        SshKeySync::users($server),
                    ),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'public_key' => ['required', 'string', 'max:16000'],
        ]);

        try {
            $key = PublicKey::parse($input['public_key']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['public_key' => $e->getMessage()]);
        }

        if (SshKey::query()->where('fingerprint', $key->fingerprint())->exists()) {
            throw ValidationException::withMessages(['public_key' => 'This key is already added.']);
        }

        SshKey::create([
            'name' => $input['name'],
            'public_key' => $key->line(),
            'fingerprint' => $key->fingerprint(),
            'user_id' => $request->user()?->id,
        ]);

        $this->sync($request, "Key \"{$input['name']}\" added.");

        return back();
    }

    public function destroy(Request $request, SshKey $sshKey): RedirectResponse
    {
        $sshKey->delete();

        $this->sync($request, "Key \"{$sshKey->name}\" removed.");

        return back();
    }

    /** Install the keys again on every server, such as after one was offline. */
    public function resend(Request $request): RedirectResponse
    {
        $this->sync($request, 'Sending your keys again.');

        return back();
    }

    private function sync(Request $request, string $message): void
    {
        $count = SshKeySync::queueAll($request->user());

        $message .= match ($count) {
            0 => ' No server is ready yet; each one gets the keys when it finishes setting up.',
            1 => ' Updating 1 server. Progress is in Activity.',
            default => " Updating {$count} servers. Progress is in Activity.",
        };

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
    }
}

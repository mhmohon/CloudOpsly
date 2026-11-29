<?php

use App\Enums\ServerStatus;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Site;
use App\Models\SshKey;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Servers\Provisioner;
use App\Ssh\KeyPair;
use App\Ssh\PublicKey;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
});

function publicKey(string $comment = 'me@laptop'): string
{
    return KeyPair::generate($comment)->publicKey;
}

it('requires login for the SSH keys page', function () {
    $this->get(route('ssh-keys.edit'))->assertRedirect(route('login'));
    $this->post(route('ssh-keys.store'))->assertRedirect(route('login'));
});

it('lists keys and the logins they open', function () {
    $server = Server::factory()->create(['ip_address' => '77.216.136.49']);
    Site::factory()->create(['server_id' => $server->id, 'system_user' => 'laravel']);
    Server::factory()->create(['status' => ServerStatus::Connecting]);
    $line = publicKey();
    SshKey::create(['name' => 'MacBook', 'public_key' => $line, 'fingerprint' => PublicKey::parse($line)->fingerprint()]);

    $this->actingAs(User::factory()->create())
        ->get(route('ssh-keys.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/ssh-keys')
            ->where('keys.0.name', 'MacBook')
            ->where('keys.0.type', 'ssh-ed25519')
            ->has('servers', 1)
            ->where('servers.0.logins', ['ssh root@77.216.136.49', 'ssh laravel@77.216.136.49']));
});

it('adds a key and installs it on every ready server', function () {
    Queue::fake();
    $ready = Server::factory()->create();
    Site::factory()->create(['server_id' => $ready->id, 'system_user' => 'laravel']);
    Site::factory()->create(['server_id' => $ready->id, 'system_user' => 'blog']);
    Server::factory()->create(['status' => ServerStatus::Connecting]);
    $line = publicKey();

    $this->actingAs(User::factory()->create())
        ->post(route('ssh-keys.store'), ['name' => 'MacBook', 'public_key' => "  {$line}\r\n"])
        ->assertSessionHasNoErrors();

    $key = SshKey::sole();
    expect($key->public_key)->toBe($line)
        ->and($key->fingerprint)->toStartWith('SHA256:');

    $task = Task::sole();
    expect($task->server_id)->toBe($ready->id)
        ->and($task->name)->toBe('Update SSH keys')
        ->and($task->script)
        ->toContain("printf '%s\\n' '{$line}'")
        ->toContain("write_panel_keys 'root'")
        ->toContain("write_panel_keys 'laravel'")
        ->toContain("write_panel_keys 'blog'");
    Queue::assertPushed(RunTask::class, 1);
});

it('refuses keys that are not plain public keys', function (string $input, string $message) {
    Queue::fake();

    $this->actingAs(User::factory()->create())
        ->post(route('ssh-keys.store'), ['name' => 'Bad', 'public_key' => $input])
        ->assertSessionHasErrors(['public_key' => $message]);

    expect(SshKey::count())->toBe(0);
})->with([
    'private key' => [KeyPair::generate('x')->privateKey, 'That is a private key. Paste the public key instead: the contents of the .pub file, such as ~/.ssh/id_ed25519.pub. Keep the private key to yourself.'],
    'garbage' => ['hello world', 'This doesn\'t look like a public key. It should start with ssh-ed25519, ssh-rsa or ecdsa-sha2-..., such as the contents of ~/.ssh/id_ed25519.pub.'],
    'options in front' => ['command="rm -rf /" '.KeyPair::generate('x')->publicKey, 'This doesn\'t look like a public key. It should start with ssh-ed25519, ssh-rsa or ecdsa-sha2-..., such as the contents of ~/.ssh/id_ed25519.pub.'],
    'cut off' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5', 'The key looks cut off or changed. Copy the whole line from the .pub file again.'],
    'two keys' => [KeyPair::generate('a')->publicKey."\n".KeyPair::generate('b')->publicKey, 'Paste one key, on a single line.'],
]);

it('refuses the same key twice, whatever its comment', function () {
    Queue::fake();
    $keys = KeyPair::generate('first');
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('ssh-keys.store'), ['name' => 'One', 'public_key' => $keys->publicKey]);
    $again = preg_replace('/first$/', 'second', $keys->publicKey);

    $this->post(route('ssh-keys.store'), ['name' => 'Two', 'public_key' => $again])
        ->assertSessionHasErrors(['public_key' => 'This key is already added.']);
});

it('removes a key from every server', function () {
    Queue::fake();
    Server::factory()->create();
    $line = publicKey();
    $key = SshKey::create(['name' => 'Old', 'public_key' => $line, 'fingerprint' => PublicKey::parse($line)->fingerprint()]);

    $this->actingAs(User::factory()->create())->delete(route('ssh-keys.destroy', $key));

    expect(SshKey::count())->toBe(0)
        ->and(Task::sole()->script)->not->toContain($line)->toContain("write_panel_keys 'root'");
});

it('installs the keys on a server once provisioning finishes', function () {
    $line = publicKey();
    SshKey::create(['name' => 'MacBook', 'public_key' => $line, 'fingerprint' => PublicKey::parse($line)->fingerprint()]);
    $this->ssh->replies(["::fact:: nginx=1.24.0\n"]);
    $server = Server::factory()->create(['status' => ServerStatus::Connecting, 'options' => Provisioner::defaultOptions()]);

    Queue::fake([RunTask::class]);
    app(Provisioner::class)->provision($server);
    $provision = Task::sole();
    (new RunTask($provision))->handle($this->ssh);

    expect($server->fresh()->status)->toBe(ServerStatus::Active)
        ->and(Task::query()->where('name', 'Update SSH keys')->sole()->script)->toContain($line);
});

it('replaces only its own block in authorized_keys', function () {
    if (! is_executable('/bin/bash')) {
        $this->markTestSkipped('bash is not available.');
    }

    $home = sys_get_temp_dir().'/panel-keys-'.uniqid();
    mkdir($home.'/.ssh', 0700, true);
    $file = $home.'/.ssh/authorized_keys';
    file_put_contents($file, "ssh-ed25519 PANELKEY cloud-panel@server\n# BEGIN cloud-panel keys. old\nssh-ed25519 OLD old\n# END cloud-panel keys\nssh-rsa HANDADDED me");
    $me = posix_getpwuid(posix_geteuid())['name'];

    $run = function (array $keys) use ($home, $me) {
        $script = Script::render('scripts.ssh-keys', ['sshKeys' => $keys, 'users' => [$me, 'no-such-user-here']])->contents;
        $process = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['HOME' => $home, 'PATH' => getenv('PATH')]);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    };

    $new = publicKey('new@laptop');
    [$code, $output] = $run([$new]);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('There is no user no-such-user-here on this server, so it was skipped.')
        ->and(file_get_contents($file))->toBe(
            "ssh-ed25519 PANELKEY cloud-panel@server\nssh-rsa HANDADDED me\n".
            "# BEGIN cloud-panel keys. Managed by the panel: this block is rewritten when keys change.\n{$new}\n# END cloud-panel keys\n"
        )
        ->and(decoct(fileperms($file) & 0777))->toBe('600');

    [$code] = $run([]);
    expect($code)->toBe(0)
        ->and(file_get_contents($file))->toBe("ssh-ed25519 PANELKEY cloud-panel@server\nssh-rsa HANDADDED me\n");

    exec('rm -rf '.escapeshellarg($home));
});

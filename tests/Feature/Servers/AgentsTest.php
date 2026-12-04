<?php

use App\Agents\AgentInstalled;
use App\Agents\AgentManager;
use App\Agents\AgentRemoved;
use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Enums\UserRole;
use App\Jobs\RunTask;
use App\Models\AiAgent;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    $this->admin = User::factory()->create();
    $this->actingAs($this->admin);
    $this->server = Server::factory()->create(['status' => ServerStatus::Active, 'ssh_user' => 'root']);
});

const ANTHROPIC_KEY = 'sk-ant-api03-abcdefghijklmnopqrstuvwxyz0123456789';

function installAgent(Server $server, array $input = []): TestResponse
{
    return test()->post(route('servers.agents.store', $server), [
        'kind' => 'openclaw', 'provider' => 'anthropic', 'api_key' => ANTHROPIC_KEY, 'sudo' => false, ...$input,
    ]);
}

function finishAgentTask(Task $task, TaskStatus $status, string $output = ''): void
{
    $task->forceFill(['status' => $status, 'output' => $output, 'finished_at' => now()])->save();
    app($task->on_finish)->handle($task);
}

it('installs OpenClaw as its own user, with a gateway on the loopback address', function () {
    installAgent($this->server)->assertSessionHasNoErrors()->assertRedirect();

    $agent = AiAgent::sole();
    $task = Task::sole();

    expect($agent)->toMatchArray(['kind' => 'openclaw', 'provider' => 'anthropic', 'status' => AiAgent::STATUS_INSTALLING, 'sudo' => false])
        ->and($agent->api_key)->toBe(ANTHROPIC_KEY)
        ->and($agent->gateway_token)->toMatch('/^[A-Za-z0-9]{48}$/')
        ->and($task->name)->toBe('Install OpenClaw')
        ->and($task->lock_key)->toBe($this->server->lockKey())
        ->and($task->meta)->toBe(['kind' => 'agent-install', 'agent_id' => $agent->id])
        ->and(array_column($task->steps, 'name'))->toBe([
            'Installing Node.js for the agents',
            'Installing OpenClaw',
            "Creating the agent's user",
            'Saving the API key',
            'Setting up OpenClaw',
            'Starting the OpenClaw gateway',
            'Checking OpenClaw',
        ])
        ->and($task->script)
        ->toContain("AGENT_USER='agent-openclaw'")
        ->toContain("--allow-scripts='openclaw' 'openclaw'@latest")
        ->toContain("API_KEY='".ANTHROPIC_KEY."'")
        ->toContain("printf '%s=%s\\n' 'ANTHROPIC_API_KEY' \"\$API_KEY\"")
        ->toContain("printf 'OPENCLAW_GATEWAY_TOKEN=%s\\n' '{$agent->gateway_token}'")
        ->toContain('--anthropic-api-key "$API_KEY"')
        ->not->toContain('--auth-choice apiKey')
        ->toContain('--reset --reset-scope config+creds+sessions')
        ->toContain('systemctl stop openclaw-gateway')
        ->toContain('--gateway-bind loopback')
        ->toContain('User=$AGENT_USER')
        ->toContain('ExecStart=$AGENT_BIN gateway --port 18789')
        ->toContain('rm -f "/etc/sudoers.d/$AGENT_USER"')
        ->not->toContain('NOPASSWD');
    Queue::assertPushed(RunTask::class);
});

it('installs Claude Code and Codex with the key each reads, and sudo when asked', function () {
    installAgent($this->server, ['kind' => 'claude-code', 'sudo' => true])->assertSessionHasNoErrors();
    installAgent($this->server, ['kind' => 'codex', 'provider' => 'openai', 'api_key' => 'sk-proj-'.str_repeat('x', 40)])->assertSessionHasNoErrors();

    [$claude, $codex] = Task::orderBy('id')->get();

    expect($claude->script)
        ->toContain("AGENT_USER='agent-claude'")
        ->toContain("'@anthropic-ai/claude-code'@latest")
        ->toContain("printf '%s ALL=(ALL) NOPASSWD:ALL\\n' \"\$AGENT_USER\"")
        ->toContain('visudo -cqf')
        ->not->toContain('openclaw-gateway')
        ->and($codex->script)
        ->toContain("AGENT_USER='agent-codex'")
        ->toContain("printf '%s=%s\\n' 'CODEX_API_KEY' \"\$API_KEY\"")
        ->toContain("printf '%s=%s\\n' 'OPENAI_API_KEY' \"\$API_KEY\"")
        ->toContain('run_agent git init -q .');
    expect(AiAgent::where('kind', 'claude-code')->sole()->gateway_token)->toBeNull();
});

it('refuses an install that cannot work', function (array $input, string $field, ?string $message) {
    AiAgent::factory()->for($this->server)->create(['kind' => 'claude-code']);

    $response = installAgent($this->server, $input);

    $message === null ? $response->assertSessionHasErrors($field) : $response->assertSessionHasErrors([$field => $message]);
    expect(Task::count())->toBe(0);
})->with([
    'a key the agent cannot use' => [['kind' => 'codex', 'provider' => 'anthropic'], 'kind', "Codex CLI can't use Anthropic keys."],
    'installed already' => [['kind' => 'claude-code'], 'kind', 'Claude Code is already installed.'],
    'an unknown agent' => [['kind' => 'gemini'], 'kind', null],
    'a key with spaces' => [['api_key' => 'sk-ant not a key at all really'], 'api_key', "That doesn't look like an API key. Paste the whole key, without spaces or quotes."],
    'a key with quotes' => [['api_key' => "sk-ant-'; rm -rf / #aaaaaaaa"], 'api_key', null],
]);

it('installs again over a failed attempt, keeping the gateway secret', function () {
    $agent = AiAgent::factory()->for($this->server)->create(['kind' => 'openclaw', 'status' => AiAgent::STATUS_FAILED, 'gateway_token' => 'kept-token']);

    installAgent($this->server, ['provider' => 'openai', 'api_key' => 'sk-proj-'.str_repeat('y', 40)])->assertSessionHasNoErrors();

    expect($agent->fresh())->toMatchArray(['status' => AiAgent::STATUS_INSTALLING, 'provider' => 'openai'])
        ->and($agent->fresh()->gateway_token)->toBe('kept-token')
        ->and(Task::sole()->script)->toContain('--auth-choice openai-api-key --secret-input-mode ref');
});

it('marks the agent ready with its version, or failed', function () {
    installAgent($this->server, ['kind' => 'claude-code']);
    $task = Task::sole();

    finishAgentTask($task, TaskStatus::Failed, "::step:: Installing Claude Code\nnpm ERR!\n");
    expect(AiAgent::sole()->status)->toBe(AiAgent::STATUS_FAILED);

    finishAgentTask($task, TaskStatus::Succeeded, "::fact:: agent_version=2.1.336\n");
    expect(AiAgent::sole())->toMatchArray(['status' => AiAgent::STATUS_ACTIVE, 'version' => '2.1.336']);
});

it('removes an agent, and the shared Node.js with the last one', function () {
    $claude = AiAgent::factory()->for($this->server)->create(['kind' => 'claude-code']);
    $openclaw = AiAgent::factory()->for($this->server)->create(['kind' => 'openclaw', 'gateway_token' => 't']);

    $this->delete(route('servers.agents.destroy', [$this->server, $openclaw]))->assertSessionHasNoErrors();
    $first = Task::latest('id')->first();
    expect($openclaw->fresh()->status)->toBe(AiAgent::STATUS_REMOVING)
        ->and($first->on_finish)->toBe(AgentRemoved::class)
        ->and($first->script)->toContain('systemctl disable --now openclaw-gateway.service')
        ->toContain('userdel --remove "$AGENT_USER"')
        ->toContain("npm uninstall --global --prefix \"\$AGENTS_ROOT/npm\" --loglevel=error 'openclaw'")
        ->not->toContain('rm -rf "${AGENTS_ROOT:?}"');

    finishAgentTask($first, TaskStatus::Succeeded);
    expect(AiAgent::find($openclaw->id))->toBeNull();

    $this->delete(route('servers.agents.destroy', [$this->server, $claude]))->assertSessionHasNoErrors();
    expect(Task::latest('id')->first()->script)->toContain('rm -rf "${AGENTS_ROOT:?}"');
});

it('sends a message on the agent\'s own lock, carrying on the conversation after the first answer', function () {
    $agent = AiAgent::factory()->for($this->server)->create(['kind' => 'claude-code']);

    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => "  What's using the disk?  "])->assertSessionHasNoErrors();
    $first = Task::sole();

    expect($first->name)->toBe('Ask Claude Code')
        ->and($first->lock_key)->toBe('agent:'.$agent->id)
        ->and($first->timeout)->toBe(AgentManager::PROMPT_TIMEOUT)
        ->and($first->meta)->toBe(['kind' => 'agent-prompt', 'agent_id' => $agent->id, 'conversation' => 1, 'prompt' => "What's using the disk?"])
        ->and($first->script)->toContain("PROMPT='What'\\''s using the disk?'")
        ->toContain('run_agent "$AGENT_BIN" --bare -p "$PROMPT" --permission-mode bypassPermissions < /dev/null');

    // One message at a time.
    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'And now?'])
        ->assertSessionHasErrors(['prompt' => 'Wait for Claude Code to answer the last message.']);

    $first->forceFill(['status' => TaskStatus::Succeeded, 'output' => "::step:: Asking Claude Code\n::reply::\n/var/log is 4 GB.\n\n::reply-end::\n"])->save();

    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'Clean it up'])->assertSessionHasNoErrors();
    expect(Task::latest('id')->first()->script)->toContain('--permission-mode bypassPermissions --continue < /dev/null');

    $messages = app(AgentManager::class)->conversation($agent);
    expect($messages)->toHaveCount(2)
        ->and($messages[0])->toMatchArray(['prompt' => "What's using the disk?", 'reply' => '/var/log is 4 GB.', 'status' => 'succeeded', 'user' => $this->admin->name])
        ->and($messages[1])->toMatchArray(['prompt' => 'Clean it up', 'reply' => '', 'status' => 'pending']);
});

it('starts a new conversation, which the agent begins fresh', function () {
    $agent = AiAgent::factory()->for($this->server)->create(['kind' => 'codex', 'provider' => 'openai']);
    Task::factory()->for($this->server)->create(['status' => TaskStatus::Succeeded, 'meta' => ['kind' => 'agent-prompt', 'agent_id' => $agent->id, 'conversation' => 1, 'prompt' => 'hi']]);

    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'again'])->assertSessionHasNoErrors();
    expect(Task::latest('id')->first()->script)->toContain('exec resume --last --skip-git-repo-check --dangerously-bypass-approvals-and-sandbox -o "$REPLY_FILE" "$PROMPT"');

    Task::query()->update(['status' => TaskStatus::Succeeded]);
    $this->post(route('servers.agents.conversation', [$this->server, $agent]))->assertSessionHasNoErrors();

    expect($agent->fresh()->conversation)->toBe(2)
        ->and(app(AgentManager::class)->conversation($agent->fresh()))->toBe([]);

    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'fresh'])->assertSessionHasNoErrors();
    expect(Task::latest('id')->first()->script)->toContain('exec --skip-git-repo-check --dangerously-bypass-approvals-and-sandbox -o "$REPLY_FILE" "$PROMPT"')
        ->not->toContain('resume');
});

it('sends OpenClaw messages to its main agent', function () {
    $agent = AiAgent::factory()->for($this->server)->create(['kind' => 'openclaw', 'gateway_token' => 'secret-token']);

    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'hello'])->assertSessionHasNoErrors();

    expect(Task::sole()->script)->toContain('run_agent "$AGENT_BIN" agent --agent main --message "$PROMPT" --timeout 840');
    $this->getJson(route('servers.agents.token', [$this->server, $agent]))->assertOk()->assertExactJson(['token' => 'secret-token']);
});

it('shows why a message got no answer', function () {
    $task = Task::factory()->for($this->server)->create([
        'output' => "::step:: Asking OpenClaw\nOpenClaw isn't installed on this server any more.\n",
    ]);

    expect(AgentManager::reply($task))->toBe("OpenClaw isn't installed on this server any more.");
});

it('refuses messages to an agent that is not ready', function () {
    $agent = AiAgent::factory()->for($this->server)->create(['status' => AiAgent::STATUS_INSTALLING]);

    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'hi'])
        ->assertSessionHasErrors(['prompt' => "Claude Code isn't ready."]);
    $this->delete(route('servers.agents.destroy', [$this->server, $agent]))
        ->assertSessionHasErrors(['agent' => 'Wait until the install has finished.']);
});

it('keeps agents to owners and admins, on their own servers', function () {
    $agent = AiAgent::factory()->for($this->server)->create(['kind' => 'openclaw', 'gateway_token' => 't']);
    $user = User::factory()->create(['role' => UserRole::User, 'workspace_id' => $this->admin->workspace_id]);

    $this->actingAs($user);
    installAgent($this->server)->assertForbidden();
    $this->post(route('servers.agents.prompt', [$this->server, $agent]), ['prompt' => 'hi'])->assertForbidden();
    $this->getJson(route('servers.agents.token', [$this->server, $agent]))->assertForbidden();
    $this->get(route('servers.show', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('agents', null));

    // An agent reached through another server's address is not found.
    $this->actingAs($this->admin);
    $other = Server::factory()->create(['status' => ServerStatus::Active]);
    $this->post(route('servers.agents.prompt', [$other, $agent]), ['prompt' => 'hi'])->assertNotFound();
});

it('lists the agents on the server page for admins', function () {
    AiAgent::factory()->for($this->server)->create(['kind' => 'openclaw', 'gateway_token' => 't', 'provider' => 'openai']);

    $this->get(route('servers.show', $this->server))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('agents.catalog.0.kind', 'openclaw')
            ->where('agents.catalog.1.providers.0.value', 'anthropic')
            ->where('agents.installed.0.label', 'OpenClaw')
            ->where('agents.installed.0.provider', 'OpenAI')
            ->where('agents.installed.0.user', 'agent-openclaw')
            ->where('agents.installed.0.gateway_port', 18789)
            ->where('agents.ssh.host', $this->server->ip_address)
            ->missing('agents.installed.0.api_key')
            ->missing('agents.installed.0.gateway_token'));
});

it('renders every agent script as valid bash', function (string $kind, string $provider, bool $sudo) {
    $agent = AiAgent::factory()->for($this->server)->create(['kind' => $kind, 'provider' => $provider, 'status' => AiAgent::STATUS_FAILED]);
    $manager = app(AgentManager::class);

    $manager->install($this->server, $kind, $provider, ANTHROPIC_KEY, $sudo);
    $agent->update(['status' => AiAgent::STATUS_ACTIVE]);
    $manager->prompt($agent, "Line one\nit's \"quoted\" \$HOME `date` সার্ভার");
    Task::query()->update(['status' => TaskStatus::Succeeded]);
    $manager->prompt($agent, 'carry on');
    $manager->remove($agent);

    foreach (Task::all() as $task) {
        $path = tempnam(sys_get_temp_dir(), 'agent');
        file_put_contents($path, $task->script);
        exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
        unlink($path);

        expect($code)->toBe(0, $task->name.":\n".implode("\n", $output));
    }

    // The prompt reaches the script as one quoted word, exactly as typed.
    expect(Task::where('meta->kind', 'agent-prompt')->oldest('id')->first()->script)
        ->toContain("PROMPT='Line one\nit'\\''s \"quoted\" \$HOME `date` সার্ভার'");
})->with([
    ['openclaw', 'anthropic', false],
    ['openclaw', 'openai', true],
    ['claude-code', 'anthropic', true],
    ['codex', 'openai', false],
]);

it('runs the install callback named on the task', function () {
    installAgent($this->server);

    expect(Task::sole()->on_finish)->toBe(AgentInstalled::class);
});

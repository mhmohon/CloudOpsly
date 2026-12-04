<?php

namespace App\Agents;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\AiAgent;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use Illuminate\Database\Eloquent\Builder;

/**
 * Installs and removes AI agents on a server, and sends them prompts.
 *
 * Installs and removals change the server, so they take its lock. Each prompt runs as a
 * task under the agent's own lock: an agent answers one prompt at a time, and talking to
 * it never waits for a deploy.
 */
class AgentManager
{
    /** The longest prompt accepted, in characters. */
    public const MAX_PROMPT = 8000;

    /** How long an agent may work on one prompt, in seconds. */
    public const PROMPT_TIMEOUT = 900;

    /** Messages shown from the current conversation. */
    public const HISTORY = 30;

    /**
     * What the server page shows: every agent on offer, and those installed with their conversation.
     *
     * @return array{catalog: list<array<string, mixed>>, installed: list<array<string, mixed>>, ssh: array{user: string, host: string, port: int}}
     */
    public function overview(Server $server): array
    {
        return [
            'catalog' => AgentCatalog::forPage(),
            'installed' => array_values($server->aiAgents()->orderBy('id')->get()
                ->map(fn (AiAgent $agent) => $this->summary($agent))
                ->all()),
            'ssh' => ['user' => $server->ssh_user, 'host' => $server->ip_address, 'port' => $server->ssh_port],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(AiAgent $agent): array
    {
        $task = $agent->server->tasks()
            ->whereIn('meta->kind', ['agent-install', 'agent-remove'])
            ->where('meta->agent_id', $agent->id)
            ->latest('id')
            ->first();

        return [
            'id' => $agent->id,
            'kind' => $agent->kind,
            'label' => $agent->label(),
            'provider' => AgentCatalog::providerLabel($agent->provider),
            'status' => $agent->status,
            'version' => $agent->version,
            'sudo' => $agent->sudo,
            'user' => $agent->systemUser(),
            'gateway_port' => $agent->kind === 'openclaw' ? AgentCatalog::OPENCLAW_PORT : null,
            'task_id' => $task?->id,
            'messages' => $agent->status === AiAgent::STATUS_ACTIVE ? $this->conversation($agent) : [],
        ];
    }

    /**
     * Why the agent can't be installed now, or null when it can.
     */
    public function installRefusal(Server $server, string $kind, string $provider): ?string
    {
        $catalog = AgentCatalog::get($kind);

        if ($server->status !== ServerStatus::Active) {
            return 'The server is not ready.';
        }

        if (! in_array($provider, $catalog['providers'], true)) {
            return "{$catalog['label']} can't use ".AgentCatalog::providerLabel($provider).' keys.';
        }

        $existing = $server->aiAgents()->where('kind', $kind)->first();
        if ($existing !== null && $existing->status !== AiAgent::STATUS_FAILED) {
            return match ($existing->status) {
                AiAgent::STATUS_INSTALLING => "{$catalog['label']} is being installed.",
                AiAgent::STATUS_REMOVING => "{$catalog['label']} is being removed. Install it again once that has finished.",
                default => "{$catalog['label']} is already installed.",
            };
        }

        return null;
    }

    /**
     * Install an agent, or install it again over a failed attempt with the key given now.
     */
    public function install(Server $server, string $kind, string $provider, #[\SensitiveParameter] string $apiKey, bool $sudo, ?User $user = null): AiAgent
    {
        $agent = $server->aiAgents()->firstOrNew(['kind' => $kind]);
        $agent->fill([
            'provider' => $provider,
            'api_key' => $apiKey,
            'sudo' => $sudo,
            'status' => AiAgent::STATUS_INSTALLING,
            'version' => null,
        ]);
        if ($kind === 'openclaw') {
            $agent->gateway_token ??= AiAgent::generateToken();
        }
        $agent->save();

        Task::queue(
            server: $server,
            name: 'Install '.$agent->label(),
            script: Script::render('scripts.agents.install', [
                ...$this->scriptValues($agent),
                'package' => AgentCatalog::get($kind)['package'],
                'provider' => $provider,
                'apiKey' => $apiKey,
                'keyVariables' => AgentCatalog::keyVariables($kind, $provider),
                'gatewayToken' => (string) $agent->gateway_token,
                'port' => AgentCatalog::OPENCLAW_PORT,
                'sudo' => $sudo,
            ]),
            onFinish: AgentInstalled::class,
            meta: ['kind' => 'agent-install', 'agent_id' => $agent->id],
            timeout: 1800,
            user: $user,
        );

        return $agent;
    }

    public function removeRefusal(AiAgent $agent): ?string
    {
        return match ($agent->status) {
            AiAgent::STATUS_INSTALLING => 'Wait until the install has finished.',
            AiAgent::STATUS_REMOVING => "{$agent->label()} is already being removed.",
            default => null,
        };
    }

    public function remove(AiAgent $agent, ?User $user = null): Task
    {
        $agent->update(['status' => AiAgent::STATUS_REMOVING]);

        $others = $agent->server->aiAgents()->whereKeyNot($agent->id)->exists();

        return Task::queue(
            server: $agent->server,
            name: 'Remove '.$agent->label(),
            script: Script::render('scripts.agents.remove', [
                ...$this->scriptValues($agent),
                'package' => AgentCatalog::get($agent->kind)['package'],
                // The shared Node.js goes with the last agent.
                'last' => ! $others,
            ]),
            onFinish: AgentRemoved::class,
            meta: ['kind' => 'agent-remove', 'agent_id' => $agent->id],
            timeout: 600,
            user: $user,
        );
    }

    public function promptRefusal(AiAgent $agent): ?string
    {
        if ($agent->status !== AiAgent::STATUS_ACTIVE) {
            return "{$agent->label()} isn't ready.";
        }

        if ($this->prompts($agent)->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])->exists()) {
            return "Wait for {$agent->label()} to answer the last message.";
        }

        return null;
    }

    /**
     * Send a message to the agent. Within a conversation the agent carries on from its
     * earlier answers; the first message of a new one starts it fresh.
     */
    public function prompt(AiAgent $agent, string $prompt, ?User $user = null): Task
    {
        $continue = $this->prompts($agent)
            ->where('meta->conversation', $agent->conversation)
            ->where('status', TaskStatus::Succeeded)
            ->exists();

        return Task::queue(
            server: $agent->server,
            name: 'Ask '.$agent->label(),
            script: Script::render('scripts.agents.prompt', [
                ...$this->scriptValues($agent),
                'prompt' => $prompt,
                'continue' => $continue,
            ]),
            lockKey: $agent->lockKey(),
            meta: ['kind' => 'agent-prompt', 'agent_id' => $agent->id, 'conversation' => $agent->conversation, 'prompt' => $prompt],
            timeout: self::PROMPT_TIMEOUT,
            user: $user,
        );
    }

    public function newConversation(AiAgent $agent): void
    {
        $agent->increment('conversation');
    }

    /**
     * The messages of the current conversation, oldest first: each prompt with the agent's reply.
     *
     * @return list<array<string, mixed>>
     */
    public function conversation(AiAgent $agent): array
    {
        return array_values($this->prompts($agent)
            ->where('meta->conversation', $agent->conversation)
            ->with('user:id,name')
            ->latest('id')
            ->limit(self::HISTORY)
            ->get()
            ->reverse()
            ->map(fn (Task $task) => [
                'id' => $task->id,
                'prompt' => (string) ($task->meta['prompt'] ?? ''),
                'reply' => self::reply($task),
                'status' => $task->status->value,
                'error' => $task->status === TaskStatus::Failed ? $task->error : null,
                'user' => $task->user?->name,
                'created_at' => $task->created_at?->toIso8601String(),
            ])
            ->all());
    }

    /**
     * What the agent printed, without the script's own lines around it.
     */
    public static function reply(Task $task): string
    {
        $output = str_replace("\r\n", "\n", (string) $task->output);
        $start = strpos($output, "::reply::\n");

        if ($start === false) {
            // The script stopped before asking: show why.
            return trim((string) preg_replace('/^::(step|fact|error)::.*$/m', '', $output));
        }

        $reply = substr($output, $start + strlen("::reply::\n"));
        $end = strpos($reply, '::reply-end::');

        return trim($end === false ? $reply : substr($reply, 0, $end));
    }

    /**
     * @return Builder<Task>
     */
    private function prompts(AiAgent $agent)
    {
        return Task::query()
            ->where('server_id', $agent->server_id)
            ->where('meta->kind', 'agent-prompt')
            ->where('meta->agent_id', $agent->id);
    }

    /**
     * What every agent script starts from.
     *
     * @return array<string, mixed>
     */
    private function scriptValues(AiAgent $agent): array
    {
        $catalog = AgentCatalog::get($agent->kind);

        return [
            'agent' => $agent->kind,
            'label' => $catalog['label'],
            'agentUser' => $agent->systemUser(),
            'bin' => $catalog['bin'],
            'root' => Script::raw(AgentCatalog::ROOT),
            'nodeRoot' => Script::raw(AgentCatalog::ROOT.'/node'),
            'nodeMajor' => AgentCatalog::NODE_MAJOR,
        ];
    }
}

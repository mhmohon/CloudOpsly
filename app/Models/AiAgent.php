<?php

namespace App\Models;

use App\Agents\AgentCatalog;
use Database\Factories\AiAgentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An AI agent installed on a server, such as OpenClaw or Claude Code. It runs as its own
 * Linux user (see AgentCatalog::user()), with the provider key stored here encrypted.
 *
 * @property string $kind one of AgentCatalog::KINDS
 * @property string $provider one of AgentCatalog::PROVIDERS
 * @property string $api_key
 * @property string|null $gateway_token OpenClaw's gateway secret, for its web chat
 * @property bool $sudo
 * @property string $status
 * @property int $conversation
 */
class AiAgent extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    /** @use HasFactory<AiAgentFactory> */
    use HasFactory;

    public const STATUS_INSTALLING = 'installing';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REMOVING = 'removing';

    protected $fillable = [
        'server_id',
        'kind',
        'provider',
        'api_key',
        'gateway_token',
        'sudo',
        'status',
        'version',
        'conversation',
    ];

    protected $hidden = ['api_key', 'gateway_token'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'gateway_token' => 'encrypted',
            'sudo' => 'boolean',
            'conversation' => 'integer',
        ];
    }

    /** Letters and numbers only, so it is safe in JSON, shell quoting and a URL. */
    public static function generateToken(): string
    {
        return Str::random(48);
    }

    public function label(): string
    {
        return AgentCatalog::label($this->kind);
    }

    /** The Linux user the agent runs as. */
    public function systemUser(): string
    {
        return AgentCatalog::user($this->kind);
    }

    /** Prompts to one agent run one at a time, without waiting for server-wide changes. */
    public function lockKey(): string
    {
        return 'agent:'.$this->id;
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}

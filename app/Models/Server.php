<?php

namespace App\Models;

use App\Enums\ServerStatus;
use App\Ssh\KeyPair;
use Carbon\CarbonImmutable;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A managed Ubuntu server the panel controls over SSH.
 *
 * @property ServerStatus $status
 * @property array{php: list<string>, node: list<string>|bool, mysql: bool, postgresql: bool, redis: bool}|null $options software requested at connection
 * @property array{passed: bool, needs_confirmation: bool, checks: list<array{name: string, status: string, message: string}>}|null $preflight
 * @property array<string, mixed>|null $software installed versions, recorded after provisioning
 * @property array{enabled: bool, reboot: bool, reboot_time: string}|null $update_settings automatic updates, as last saved from the panel
 * @property array<string, mixed>|null $stats
 * @property CarbonImmutable|null $stats_updated_at
 * @property CarbonImmutable|null $provisioned_at
 * @property CarbonImmutable|null $last_seen_at when the monitor last reached it
 */
class Server extends Model
{
    use Concerns\BelongsToWorkspace;

    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    protected $fillable = [
        'workspace_id',
        'name',
        'ip_address',
        'ssh_port',
        'ssh_user',
        'status',
        'options',
        'preflight',
        'software',
        'update_settings',
        'stats',
        'stats_updated_at',
        'provision_task_id',
        'private_key',
        'public_key',
        'host_key_fingerprint',
        'os_name',
        'os_version',
        'provisioned_at',
    ];

    protected $hidden = [
        'private_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => ServerStatus::class,
            'ssh_port' => 'integer',
            'private_key' => 'encrypted',
            'options' => 'array',
            'preflight' => 'array',
            'software' => 'array',
            'update_settings' => 'array',
            'stats' => 'array',
            'stats_updated_at' => 'datetime',
            'provisioned_at' => 'datetime',
            'monitor_failures' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * Give the server a fresh SSH key pair. The private key is stored encrypted.
     */
    public function assignNewKeyPair(): static
    {
        $keys = KeyPair::generate('cloud-panel@'.(Str::slug($this->name) ?: 'server'));

        $this->private_key = $keys->privateKey;
        $this->public_key = $keys->publicKey;

        return $this;
    }

    /**
     * The lock key that serialises tasks changing this server's shared state.
     */
    public function lockKey(): string
    {
        return 'server:'.$this->id;
    }

    /** Seconds between the restart task finishing and the server going down. */
    public const RESTART_DELAY_SECONDS = 5;

    /**
     * The newest restart asked for in the last half hour, while the page may still be waiting for it.
     */
    public function recentRestart(): ?Task
    {
        return $this->tasks()
            ->where('meta->kind', 'reboot')
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest('id')
            ->first();
    }

    /**
     * The services the panel installed, which may be restarted from the server page.
     *
     * @return list<string>
     */
    public function restartableServices(): array
    {
        $software = $this->software ?? [];
        $php = is_array($software['php'] ?? null) ? array_keys($software['php']) : [];

        return array_values(array_filter([
            'nginx',
            ...array_map(fn (int|string $version) => "php{$version}-fpm", $php),
            isset($software['mysql']) ? 'mysql' : null,
            isset($software['postgresql']) ? 'postgresql' : null,
            isset($software['redis']) ? 'redis-server' : null,
            'supervisor',
        ]));
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<ServerMetric, $this> */
    public function metrics(): HasMany
    {
        return $this->hasMany(ServerMetric::class);
    }

    /** @return HasMany<Alert, $this> */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }

    /** @return HasMany<Site, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    /** @return HasMany<Database, $this> */
    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    /** @return HasMany<AiAgent, $this> */
    public function aiAgents(): HasMany
    {
        return $this->hasMany(AiAgent::class);
    }

    /** @return HasMany<RedisUser, $this> */
    public function redisUsers(): HasMany
    {
        return $this->hasMany(RedisUser::class);
    }

    /**
     * @return list<string> PHP versions installed during provisioning, oldest first
     */
    public function phpVersions(): array
    {
        return array_map('strval', array_keys($this->software['php'] ?? []));
    }

    /**
     * The PHP version the `php` command runs. Servers set up before the default was
     * recorded used the newest version installed.
     */
    public function defaultPhpVersion(): ?string
    {
        $versions = $this->phpVersions();
        $default = (string) ($this->software['defaults']['php'] ?? '');

        return in_array($default, $versions, true) ? $default : (end($versions) ?: null);
    }

    /**
     * Installed Node.js releases by major version, oldest first, such as ['22' => '22.21.1'].
     * Servers set up before several versions were possible have just the one in `node`.
     *
     * @return array<string, string>
     */
    public function nodeReleases(): array
    {
        $releases = $this->software['node_versions'] ?? null;

        if (is_array($releases)) {
            return array_combine(array_map('strval', array_keys($releases)), array_values($releases));
        }

        $legacy = $this->software['node'] ?? null;

        return is_string($legacy) && $legacy !== '' ? [(string) strtok($legacy, '.') => $legacy] : [];
    }

    /**
     * @return list<string> major versions of Node.js installed, oldest first
     */
    public function nodeVersions(): array
    {
        return array_map('strval', array_keys($this->nodeReleases()));
    }

    /**
     * The Node.js major version the `node` command runs.
     */
    public function defaultNodeVersion(): ?string
    {
        $versions = $this->nodeVersions();
        $default = (string) ($this->software['defaults']['node'] ?? '');

        return in_array($default, $versions, true) ? $default : (end($versions) ?: null);
    }

    public function hasSoftware(string $name): bool
    {
        return isset($this->software[$name]);
    }

    /** @return BelongsTo<Task, $this> */
    public function provisionTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'provision_task_id');
    }
}

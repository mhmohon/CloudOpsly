<?php

namespace App\Models;

use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Sites\SiteNaming;
use Carbon\CarbonImmutable;
use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A website on a server.
 *
 * @property SiteType $type
 * @property SiteStatus $status
 * @property list<string>|null $aliases
 * @property bool $redirect_aliases
 * @property bool $compression
 * @property bool $browser_cache
 * @property CarbonImmutable|null $uptime_checked_at
 * @property CarbonImmutable|null $ssl_expires_at
 * @property CarbonImmutable|null $ssl_checked_at
 * @property string|null $deploy_key_public
 * @property string|null $deploy_key_private
 */
class Site extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    /** @use HasFactory<SiteFactory> */
    use HasFactory;

    /** Releases kept on the server for rollback. */
    public const KEEP_RELEASES = 5;

    protected $fillable = [
        'server_id',
        'domain',
        'directory',
        'aliases',
        'redirect_aliases',
        'compression',
        'browser_cache',
        'type',
        'status',
        'system_user',
        'repository',
        'github_installation_id',
        'deploy_key_public',
        'deploy_key_private',
        'branch',
        'php_version',
        'node_port',
        'node_version',
        'web_directory',
        'deploy_script',
        'auto_deploy',
        'wait_for_checks',
        'deploy_hook_token',
        'auto_deploy_check',
        'spa_fallback',
        'scheduler',
        'ssl_status',
        'ssl_error',
        'current_release',
        'wordpress_target',
        'wordpress_admin_user',
        'wordpress_admin_email',
        'wordpress_admin_password',
        'setup_task_id',
    ];

    protected $attributes = [
        'compression' => true,
        'browser_cache' => true,
    ];

    protected $hidden = ['wordpress_admin_password', 'deploy_hook_token', 'deploy_key_private'];

    protected function casts(): array
    {
        return [
            'type' => SiteType::class,
            'status' => SiteStatus::class,
            'aliases' => 'array',
            'redirect_aliases' => 'boolean',
            'compression' => 'boolean',
            'browser_cache' => 'boolean',
            'auto_deploy' => 'boolean',
            'wait_for_checks' => 'boolean',
            'deploy_hook_token' => 'encrypted',
            'deploy_key_private' => 'encrypted',
            'auto_deploy_check' => 'array',
            'spa_fallback' => 'boolean',
            'scheduler' => 'boolean',
            'node_port' => 'integer',
            'wordpress_admin_password' => 'encrypted',
            'uptime_failures' => 'integer',
            'uptime_response_ms' => 'integer',
            'uptime_checked_at' => 'datetime',
            'ssl_expires_at' => 'datetime',
            'ssl_checked_at' => 'datetime',
        ];
    }

    /** /home/<user> */
    public function homePath(): string
    {
        return '/home/'.$this->system_user;
    }

    /** /home/<user>/<folder>. The folder keeps the first domain's name when the domain changes. */
    public function rootPath(): string
    {
        return $this->homePath().'/'.$this->directoryName();
    }

    public function directoryName(): string
    {
        return $this->directory ?? $this->domain;
    }

    /** A panel-made domain such as shop.203-0-113-10.sslip.io, used until the site goes live. */
    public function hasTestDomain(): bool
    {
        return SiteNaming::isTestDomain($this->domain);
    }

    /** Where Nginx serves files from. */
    public function webRoot(): string
    {
        $base = $this->type->usesReleases() ? $this->rootPath().'/current' : $this->rootPath().'/public';
        $dir = trim($this->web_directory, '/');

        return $dir === '' ? $base : $base.'/'.$dir;
    }

    /** @return list<string> */
    public function serverNames(): array
    {
        return array_values(array_unique([$this->domain, ...($this->aliases ?? [])]));
    }

    /**
     * The aliases that answer with a 301 to the main domain, when the site redirects them.
     *
     * @return list<string>
     */
    public function redirectedAliases(): array
    {
        return $this->redirect_aliases ? array_values(array_diff($this->serverNames(), [$this->domain])) : [];
    }

    public function lockKey(): string
    {
        return 'site:'.$this->id;
    }

    public function phpSocket(): string
    {
        return "/run/php/php{$this->php_version}-fpm-{$this->system_user}.sock";
    }

    public function url(): string
    {
        return ($this->ssl_status === 'issued' ? 'https://' : 'http://').$this->domain;
    }

    /**
     * The secret address CI tools call to deploy the site, or null while it is turned off.
     */
    public function deployHookUrl(): ?string
    {
        if ($this->deploy_hook_token === null) {
            return null;
        }

        return Setting::panelUrl().'/hooks/deploy/'.$this->id.'/'.$this->deploy_hook_token;
    }

    /**
     * Whether the code is read through the site's own deploy key rather than the GitHub App.
     */
    public function usesDeployKey(): bool
    {
        return $this->deploy_key_private !== null && $this->github_installation_id === null && $this->repository !== null;
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<GithubInstallation, $this> */
    public function installation(): BelongsTo
    {
        return $this->belongsTo(GithubInstallation::class, 'github_installation_id');
    }

    /** @return HasMany<Deployment, $this> */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /** @return HasOne<Database, $this> */
    public function database(): HasOne
    {
        return $this->hasOne(Database::class);
    }

    /** @return HasOne<RedisUser, $this> */
    public function redisUser(): HasOne
    {
        return $this->hasOne(RedisUser::class);
    }

    /** @return HasMany<Daemon, $this> */
    public function daemons(): HasMany
    {
        return $this->hasMany(Daemon::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function setupTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'setup_task_id');
    }
}

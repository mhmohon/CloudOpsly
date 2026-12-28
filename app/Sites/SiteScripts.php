<?php

namespace App\Sites;

use App\Enums\DeploymentStatus;
use App\Enums\SiteType;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\RedisUser;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SshKey;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Servers\Runtimes;
use Illuminate\Support\Str;

/**
 * Builds the scripts that act on a site from its stored settings.
 */
final class SiteScripts
{
    /**
     * The values every site script starts from.
     *
     * @return array<string, mixed>
     */
    public static function base(Site $site): array
    {
        $kind = match ($site->type) {
            SiteType::Node => 'node',
            SiteType::Static => 'static',
            default => 'php',
        };

        return [
            'user' => $site->system_user,
            'domain' => $site->domain,
            'directory' => $site->directoryName(),
            'owner' => self::owner($site),
            'type' => $site->type->value,
            'phpVersion' => $site->type->usesPhp() ? $site->php_version : null,
            'nodeVersion' => $site->type === SiteType::Node ? ($site->node_version ?? $site->server->defaultNodeVersion()) : null,
            'nodeRoot' => Script::raw(Runtimes::NODE_ROOT),
            'daemons' => $site->daemons()->get()->map(fn ($daemon) => $daemon->programName())->all(),
            'healthAttempts' => $site->type === SiteType::Node ? 20 : 5,
            'keepReleases' => Site::KEEP_RELEASES,
            'sslEmail' => self::sslEmail(),
            'nginx' => [
                'serverNames' => Script::raw(implode(' ', $site->serverNames())),
                // With redirected aliases the site itself answers only on its domain; the aliases get
                // their own server blocks that send every request to it. The certificate covers them all.
                'siteNames' => Script::raw(implode(' ', array_diff($site->serverNames(), $site->redirectedAliases()))),
                'redirectNames' => $site->redirectedAliases() === [] ? null : Script::raw(implode(' ', $site->redirectedAliases())),
                'mainDomain' => Script::raw($site->domain),
                'domains' => array_map(Script::raw(...), $site->serverNames()),
                'certName' => Script::raw($site->domain),
                'acmeRoot' => Script::raw($site->rootPath().'/acme'),
                'logName' => Script::raw($site->domain),
                'kind' => Script::raw($kind),
                'nodePort' => Script::raw((string) $site->node_port),
                'webRoot' => Script::raw($site->webRoot()),
                'phpSocket' => Script::raw($site->phpSocket()),
                'spa' => $site->spa_fallback,
                'compression' => $site->compression,
                // A name of its own per site: Nginx variables are shared by every site on the server.
                'cacheVariable' => $site->browser_cache ? Script::raw('$panel_cache_'.$site->id) : null,
                // Nginx 1.25.1 replaced "listen ... http2" with its own "http2 on;" directive.
                'http2Directive' => version_compare((string) ($site->server->software['nginx'] ?? '0'), '1.25.1', '>='),
            ],
        ];
    }

    /**
     * First setup: user, folders, database, PHP pool or app service, Nginx, then the first deploy.
     *
     * @param  array{title: string, user: string, email: string, password: string}|null  $wordpress
     * @param  string|null  $resumeFrom  the step a retry continues from, see resumeStep()
     */
    public static function create(
        Site $site,
        ?Deployment $deployment,
        ?Database $database,
        ?string $token,
        bool $issueSsl,
        ?array $wordpress = null,
        ?string $resumeFrom = null,
    ): Script {
        return self::resumable('scripts.sites.create', [
            ...self::base($site),
            ...($deployment !== null ? self::release($site, $deployment, $token, $database, firstDeploy: true) : []),
            'database' => $database !== null ? self::database($database) : null,
            ...self::redisValues($site, self::setupRedis($site)),
            'issueSsl' => $issueSsl,
            'wordpress' => $wordpress,
            // The site user gets the keys from Settings, so people can log in as it.
            'sshKeys' => SshKey::lines((int) $site->server->workspace_id),
        ], $resumeFrom);
    }

    /**
     * @param  string|null  $resumeFrom  the step a retry continues from, see resumeStep()
     */
    /**
     * @param  string|null  $commit  Build from this exact commit rather than the branch's newest one.
     */
    public static function deploy(Site $site, Deployment $deployment, ?string $token, ?string $resumeFrom = null, ?string $commit = null): Script
    {
        return self::resumable('scripts.sites.deploy', [
            ...self::base($site),
            ...self::release($site, $deployment, $token, null, firstDeploy: false),
            'commit' => $commit !== null && preg_match('/^[0-9a-f]{40}$/', $commit) === 1 ? $commit : null,
        ], $resumeFrom);
    }

    /**
     * The step a retry of a failed setup or deploy continues from, or null to run everything.
     */
    public static function resumeStep(Site $site, Task $failed): ?string
    {
        $step = $failed->failedStep();

        // A failed health check has already put the previous release back, and its cause is
        // usually a setting the build reads. So the release is built again before it goes live.
        if ($step === 'Checking the site' && $site->type->usesReleases()) {
            return 'Running the deploy script';
        }

        return $step;
    }

    /**
     * Identifies what the setup steps before the first deploy are built from: the user,
     * database, PHP pool and Nginx settings. A retry only skips those steps when it is unchanged.
     */
    public static function setupFingerprint(Site $site, ?Database $database): string
    {
        return hash('sha256', (string) json_encode([
            self::base($site),
            $database !== null ? self::database($database) : null,
            ($redis = self::setupRedis($site)) !== null ? self::redis($redis) : null,
        ]));
    }

    /**
     * Render a script whose steps can be skipped. A script skips every step until the one
     * it continues from, so that step must be one the script really has.
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    private static function resumable(string $view, array $data, ?string $resumeFrom): Script
    {
        $script = Script::render($view, [...$data, 'resumeFrom' => $resumeFrom]);

        if ($resumeFrom === null || in_array($resumeFrom, $script->plannedSteps(), true)) {
            return $script;
        }

        return Script::render($view, [...$data, 'resumeFrom' => null]);
    }

    public static function rollback(Site $site, string $release): Script
    {
        return Script::render('scripts.sites.rollback', [...self::base($site), 'release' => $release]);
    }

    public static function ssl(Site $site): Script
    {
        return Script::render('scripts.sites.ssl', self::base($site));
    }

    /**
     * Move the site to a new domain. $site already carries the new domain, unsaved.
     */
    public static function changeDomain(Site $site, string $oldDomain): Script
    {
        return Script::render('scripts.sites.domain', [...self::base($site), 'oldDomain' => $oldDomain]);
    }

    /**
     * A command the user typed, run as the site user where the site is served from.
     */
    public static function command(Site $site, string $command): Script
    {
        $workDir = match (true) {
            $site->type->usesReleases() => $site->rootPath().'/current',
            $site->type === SiteType::WordPress => $site->rootPath().'/public',
            default => $site->rootPath(),
        };

        return Script::render('scripts.sites.command', [
            ...self::base($site),
            'workDir' => Script::raw($workDir),
            'command' => $command,
        ]);
    }

    public static function nginx(Site $site): Script
    {
        return Script::render('scripts.sites.nginx', self::base($site));
    }

    /**
     * After the aliases of a site with HTTPS changed: rewrite Nginx, then reissue the certificate
     * for the domain and its new aliases. If that fails the old certificate stays in use.
     */
    public static function aliases(Site $site): Script
    {
        return Script::render('scripts.sites.aliases', self::base($site));
    }

    /**
     * Saves .env, then on Laravel sites runs `optimize:clear` and/or `config:cache`
     * in the live release, in that order, so the new values are what the site reads.
     */
    public static function environment(Site $site, string $contents, bool $clearCaches = true, bool $cacheConfig = true): Script
    {
        $contents = rtrim(str_replace("\r\n", "\n", $contents))."\n";

        return Script::render('scripts.sites.environment', [
            ...self::base($site),
            'contents' => Script::raw(rtrim($contents, "\n")),
            'terminator' => Script::raw('PANEL_ENV_'.Str::upper(Str::random(16))),
            'clearCaches' => $clearCaches,
            'cacheConfig' => $cacheConfig,
        ]);
    }

    public static function daemons(Site $site): Script
    {
        $site->loadMissing('daemons');
        $programs = [];

        foreach ($site->daemons as $daemon) {
            $daemon->setRelation('site', $site);
            $programs[] = [
                'name' => $daemon->programName(),
                // Supervisor expands %(...)s, so a literal % must be doubled.
                'command' => Script::raw(str_replace('%', '%%', escapeshellarg('exec '.$daemon->command))),
                'directory' => $site->rootPath().'/current',
                'user' => $site->system_user,
                'home' => $site->homePath(),
                'path' => $site->homePath().'/.panel-bin:/usr/local/bin:/usr/bin:/bin',
                'processes' => $daemon->processes,
                'log' => $site->rootPath().'/shared/daemon-'.$daemon->id.'.log',
            ];
        }

        return Script::render('scripts.sites.daemons', [...self::base($site), 'programs' => $programs]);
    }

    public static function scheduler(Site $site, bool $enabled): Script
    {
        return Script::render('scripts.sites.scheduler', [...self::base($site), 'enabled' => $enabled]);
    }

    public static function delete(Site $site, ?Database $database): Script
    {
        return Script::render('scripts.sites.delete', [
            ...self::base($site),
            'certName' => Script::raw($site->domain),
            'logNames' => array_map(Script::raw(...), self::pastDomains($site)),
            'database' => $database !== null ? self::database($database) : null,
            'redis' => $site->redisUser !== null ? self::redis($site->redisUser) : null,
        ]);
    }

    /**
     * The site's domain and every domain it had before, whose Nginx logs may still be on the server.
     * Only names that are valid domains are returned, since they are placed in the script unquoted.
     *
     * @return list<string>
     */
    public static function pastDomains(Site $site): array
    {
        $earlier = Task::query()
            ->where('server_id', $site->server_id)
            ->where('meta->kind', 'domain')
            ->where('meta->site_id', $site->id)
            ->get()
            ->map(fn (Task $task) => (string) ($task->meta['old_domain'] ?? ''))
            ->all();

        return array_values(array_unique(array_filter(
            [$site->domain, ...$earlier],
            fn (string $domain) => preg_match(SiteNaming::DOMAIN_PATTERN, $domain) === 1,
        )));
    }

    /**
     * @return array<string, mixed>
     */
    public static function database(Database $database): array
    {
        return [
            'engine' => $database->engine->value,
            'name' => $database->name,
            'username' => $database->username,
            'password' => $database->password,
        ];
    }

    /**
     * @return array{username: string, password: string, prefix: string, database: int, cacheDatabase: int}
     */
    public static function redis(RedisUser $redis): array
    {
        return [
            'username' => $redis->username,
            'password' => $redis->password,
            'prefix' => $redis->prefix,
            'database' => $redis->database,
            'cacheDatabase' => $redis->cache_database,
        ];
    }

    /**
     * Everything a Redis script needs: the user, the settings for the site, and the site itself.
     *
     * @return array<string, mixed>
     */
    public static function redisValues(Site $site, ?RedisUser $redis): array
    {
        return [
            'redis' => $redis !== null ? self::redis($redis) : null,
            'redisEnv' => $redis !== null ? self::redisEnvironment($site, $redis) : [],
            'redisWordPress' => $redis !== null ? self::redisWordPress($redis) : [],
            'redisDatabases' => Script::raw((string) RedisUser::DATABASES),
        ];
    }

    /**
     * What goes into the site's .env. A Laravel site also moves its cache, queue and
     * sessions to Redis; Horizon's keys get the same prefix, or the user could not reach them.
     * REDIS_URL is left out for Laravel, where it would put the cache in the queue's database.
     *
     * @return array<string, string>
     */
    public static function redisEnvironment(Site $site, RedisUser $redis): array
    {
        if (! $site->type->hasEnvironment()) {
            return [];
        }

        $connection = [
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => (string) RedisUser::PORT,
            'REDIS_USERNAME' => $redis->username,
            'REDIS_PASSWORD' => $redis->password,
            'REDIS_DB' => (string) $redis->database,
        ];

        if ($site->type !== SiteType::Laravel) {
            return [
                ...$connection,
                'REDIS_PREFIX' => $redis->prefix,
                'REDIS_URL' => sprintf('redis://%s:%s@127.0.0.1:%d/%d', $redis->username, $redis->password, RedisUser::PORT, $redis->database),
            ];
        }

        return [
            ...$connection,
            'REDIS_CACHE_DB' => (string) $redis->cache_database,
            'REDIS_PREFIX' => $redis->prefix,
            'HORIZON_PREFIX' => $redis->prefix.'horizon:',
            'CACHE_STORE' => 'redis',
            'QUEUE_CONNECTION' => 'redis',
            'SESSION_DRIVER' => 'redis',
        ];
    }

    /**
     * The wp-config.php constants the Redis Object Cache plugin reads. A username and
     * password are given to it as a PHP array.
     *
     * @return array<string, array{value: string, raw: bool}>
     */
    public static function redisWordPress(RedisUser $redis): array
    {
        return [
            'WP_REDIS_HOST' => ['value' => '127.0.0.1', 'raw' => false],
            'WP_REDIS_PORT' => ['value' => (string) RedisUser::PORT, 'raw' => true],
            'WP_REDIS_DATABASE' => ['value' => (string) $redis->database, 'raw' => true],
            'WP_REDIS_PREFIX' => ['value' => $redis->prefix, 'raw' => false],
            'WP_REDIS_PASSWORD' => ['value' => "['{$redis->username}', '{$redis->password}']", 'raw' => true],
        ];
    }

    /** The Redis user a site's setup creates, unless it is on its way out. */
    private static function setupRedis(Site $site): ?RedisUser
    {
        $redis = $site->redisUser;

        return $redis !== null && $redis->status !== RedisUser::STATUS_REMOVING ? $redis : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function release(Site $site, Deployment $deployment, ?string $token, ?Database $database, bool $firstDeploy): array
    {
        $values = [
            'release' => $deployment->release,
            'repository' => $site->repository,
            'branch' => $site->branch,
            'token' => $token,
            // Without the GitHub App, a private repository is read with the site's deploy key.
            'deployKey' => $token === null && $site->usesDeployKey() ? base64_encode((string) $site->deploy_key_private) : null,
            'githubKnownHosts' => DeployKey::GITHUB_KNOWN_HOSTS,
            'staleReleases' => self::staleReleases($site, $deployment),
            'deployScript' => Script::raw(trim((string) $site->deploy_script) ?: 'true'),
            'envDefaults' => $firstDeploy ? self::envDefaults($site, $database) : ($site->type->hasEnvironment() ? [] : null),
            'envResync' => $firstDeploy ? self::envResync($site, $database) : null,
        ];

        if ($site->type === SiteType::WordPress && $site->wordpress_target !== null) {
            [$kind, $name] = explode(':', $site->wordpress_target, 2);
            $values['wordpressTarget'] = [
                'folder' => Script::raw($kind === 'plugin' ? 'plugins' : 'themes'),
                'name' => Script::raw($name),
            ];
        }

        return $values;
    }

    /**
     * Release folders that earlier failed deploys left on the server, other than the
     * one this deployment builds in. A failed release is kept for its retry, then removed
     * by the next run that does not continue it.
     *
     * @return list<string>
     */
    private static function staleReleases(Site $site, Deployment $deployment): array
    {
        $live = $site->deployments()->where('status', DeploymentStatus::Succeeded)->select('release');

        return array_values($site->deployments()
            ->where('status', DeploymentStatus::Failed)
            ->whereNull('rollback_of_id')
            ->where('release', '!=', $deployment->release)
            ->whereNotIn('release', $live)
            ->latest('id')
            ->limit(5)
            ->pluck('release')
            ->map(fn (mixed $release) => (string) $release)
            // Only ever a release folder's name: an empty value here would remove every release.
            ->filter(fn (string $release) => preg_match('/^\d{14}-\d+$/', $release) === 1 && $release !== $site->current_release)
            ->unique()
            ->all());
    }

    /**
     * Who owns the site's folder: this panel's id and the site's id, then the panel's
     * address for people reading the marker. Only the first two words are compared.
     */
    public static function owner(Site $site): string
    {
        return Setting::panelId().' site-'.$site->id.' '.Setting::panelUrl();
    }

    /**
     * Settings a site's .env must have after its first deploy, even when an .env was already
     * there (from an earlier attempt, or the app's own defaults): setup has just given the
     * database user and Redis user their passwords, so older values would lock the site out.
     *
     * @return array<string, string>
     */
    private static function envResync(Site $site, ?Database $database): array
    {
        $redis = self::setupRedis($site);

        return [
            ...(array) self::envDatabase($site, $database),
            ...($redis !== null ? self::redisEnvironment($site, $redis) : []),
        ];
    }

    /**
     * The database settings a Laravel site's .env gets from the database made for it.
     *
     * @return array<string, string>|null
     */
    private static function envDatabase(Site $site, ?Database $database): ?array
    {
        if ($database === null || $site->type !== SiteType::Laravel) {
            return null;
        }

        return [
            'DB_CONNECTION' => $database->engine->laravelDriver(),
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => (string) $database->engine->port(),
            'DB_DATABASE' => $database->name,
            'DB_USERNAME' => $database->username,
            'DB_PASSWORD' => $database->password,
        ];
    }

    /**
     * Values written into a new .env on the first deploy.
     *
     * @return array<string, string>|null
     */
    private static function envDefaults(Site $site, ?Database $database): ?array
    {
        if (! $site->type->hasEnvironment()) {
            return null;
        }

        $redis = self::setupRedis($site);
        $redisEnv = $redis !== null ? self::redisEnvironment($site, $redis) : [];

        if ($site->type !== SiteType::Laravel) {
            return $redisEnv;
        }

        $values = [
            ...$redisEnv,
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_URL' => $site->url(),
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        ];

        if ($database === null) {
            return [...$values, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $site->rootPath().'/shared/database.sqlite'];
        }

        return [...$values, ...(array) self::envDatabase($site, $database)];
    }

    /**
     * The address Let's Encrypt registers the certificate under. It rejects made-up
     * domains such as example.test, so those register without an email instead.
     */
    public static function sslEmail(): ?string
    {
        $email = User::query()->orderBy('id')->value('email');

        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $domain = strtolower(substr($email, strrpos($email, '@') + 1));
        $reserved = '/(^|\\.)(example\\.(com|net|org)|localhost)$|\\.(test|example|invalid|local|localhost|internal)$/';

        return preg_match($reserved, $domain) === 1 || ! str_contains($domain, '.') ? null : $email;
    }
}

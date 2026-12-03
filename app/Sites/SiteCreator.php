<?php

namespace App\Sites;

use App\Databases\RedisManager;
use App\Enums\DatabaseEngine;
use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\GitHub\GitHubClient;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\GithubInstallation;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-click site creation: records the site, its database and first deployment,
 * then queues a single setup task that does everything on the server.
 */
class SiteCreator
{
    public function __construct(private GitHubClient $github, private Dns $dns, private RedisManager $redis) {}

    /**
     * @param  array{
     *     domain: string, aliases?: list<string>, type: SiteType, repository?: string|null,
     *     installation?: GithubInstallation|null, deploy_key?: array{private: string, public: string}|null, branch?: string|null, php_version?: string|null, node_version?: string|null,
     *     web_directory?: string, deploy_script?: string|null, auto_deploy?: bool, spa_fallback?: bool,
     *     database?: DatabaseEngine|null, redis?: bool, wordpress?: array{title: string, user: string, email: string}|null,
     *     wordpress_target?: string|null,
     * }  $input
     */
    public function create(Server $server, array $input, ?User $user = null): Site
    {
        $site = DB::transaction(function () use ($server, $input) {
            $type = $input['type'];

            $site = Site::create([
                'server_id' => $server->id,
                'domain' => $input['domain'],
                'directory' => $input['domain'],
                'aliases' => $input['aliases'] ?? [],
                'type' => $type,
                'status' => SiteStatus::Creating,
                'system_user' => SiteNaming::systemUser($input['domain']),
                'repository' => $input['repository'] ?? null,
                'github_installation_id' => ($input['installation'] ?? null)?->id,
                'deploy_key_public' => ($input['installation'] ?? null) === null ? ($input['deploy_key']['public'] ?? null) : null,
                'deploy_key_private' => ($input['installation'] ?? null) === null ? ($input['deploy_key']['private'] ?? null) : null,
                'branch' => $input['branch'] ?? null,
                'php_version' => $type->usesPhp() ? ($input['php_version'] ?? null) : null,
                'node_port' => $type === SiteType::Node ? SiteNaming::nextNodePort($server) : null,
                'node_version' => $type === SiteType::Node ? ($input['node_version'] ?? $server->defaultNodeVersion()) : null,
                // WordPress is served from its own folder and Node.js apps are proxied, so neither uses a web folder.
                'web_directory' => in_array($type, [SiteType::WordPress, SiteType::Node], true)
                    ? ''
                    : trim($input['web_directory'] ?? $type->defaultWebDirectory(), '/'),
                'deploy_script' => $input['deploy_script'] ?? $type->defaultDeployScript(),
                // Pushes only reach the panel through the GitHub App.
                'auto_deploy' => ($input['auto_deploy'] ?? true) && ($input['repository'] ?? null) !== null && ($input['installation'] ?? null) !== null,
                'spa_fallback' => $input['spa_fallback'] ?? false,
                'wordpress_target' => $type === SiteType::WordPress ? ($input['wordpress_target'] ?? null) : null,
                'wordpress_admin_user' => $input['wordpress']['user'] ?? null,
                'wordpress_admin_email' => $input['wordpress']['email'] ?? null,
                'wordpress_admin_password' => $type === SiteType::WordPress ? Str::password(24, symbols: false) : null,
            ]);

            $engine = $type === SiteType::WordPress ? DatabaseEngine::MySql : ($input['database'] ?? null);

            if ($engine !== null) {
                $name = $this->uniqueDatabaseName($server, $engine, $site->domain);

                Database::create([
                    'server_id' => $server->id,
                    'site_id' => $site->id,
                    'engine' => $engine,
                    'name' => $name,
                    'username' => $name,
                    'password' => Database::generatePassword(),
                    'status' => Database::STATUS_CREATING,
                ]);
            }

            if (($input['redis'] ?? false) && $type->supportsRedis()) {
                $this->redis->record($site);
            }

            return $site;
        });

        $this->setup($site, $user, $input['wordpress']['title'] ?? $site->domain);

        return $site;
    }

    /**
     * Queue (or re-queue after a failure) the setup task. The script is idempotent.
     *
     * With $resume, a retry of a failed setup continues from the step that failed. It
     * runs from the top instead when the settings the earlier steps were built from have changed.
     */
    public function setup(Site $site, ?User $user = null, ?string $wordpressTitle = null, bool $resume = false): Task
    {
        $site->load('server', 'database', 'redisUser', 'installation', 'setupTask');
        $usesReleases = $site->type->usesReleases();
        $fingerprint = SiteScripts::setupFingerprint($site, $site->database);

        $failed = $resume ? $site->setupTask : null;
        $resumeFrom = $failed !== null
            && $failed->status === TaskStatus::Failed
            && ($failed->meta['fingerprint'] ?? null) === $fingerprint
                ? SiteScripts::resumeStep($site, $failed)
                : null;

        $failedDeployment = $resumeFrom !== null ? $this->resumableDeployment($site, $failed) : null;
        $deployment = match (true) {
            ! $usesReleases => null,
            $failedDeployment !== null => $this->continueDeployment($failedDeployment, Deployment::TRIGGER_CREATE, $user),
            default => $this->newDeployment($site, Deployment::TRIGGER_CREATE, $user),
        };

        // A retry reuses the title chosen when the site was created.
        $wordpressTitle ??= $site->setupTask?->meta['wordpress_title'] ?? null;

        $wordpress = $site->type === SiteType::WordPress ? [
            'title' => $wordpressTitle ?? $site->domain,
            'user' => (string) $site->wordpress_admin_user,
            'email' => (string) $site->wordpress_admin_email,
            'password' => (string) $site->wordpress_admin_password,
        ] : null;

        $task = Task::queue(
            server: $site->server,
            name: 'Create '.$site->domain,
            script: SiteScripts::create(
                $site,
                $deployment,
                $site->database,
                $deployment !== null ? $this->token($site) : null,
                $this->canIssueSsl($site),
                $wordpress,
                $resumeFrom,
            ),
            onFinish: SiteSetupFinished::class,
            meta: [
                'kind' => 'site-setup',
                'site_id' => $site->id,
                'deployment_id' => $deployment?->id,
                'wordpress_title' => $wordpress['title'] ?? null,
                'fingerprint' => $fingerprint,
            ],
            timeout: 1800,
            user: $user,
            resumeFrom: $resumeFrom,
        );

        $deployment?->update(['task_id' => $task->id]);
        $site->update(['setup_task_id' => $task->id, 'status' => SiteStatus::Creating]);

        return $task;
    }

    /**
     * Whether Let's Encrypt can reach the site now. A test domain always resolves to the
     * server, but only a public IP can be checked from the internet.
     */
    public function canIssueSsl(Site $site): bool
    {
        if ($site->hasTestDomain()) {
            return filter_var($site->server->ip_address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return $this->dns->pointsTo($site->domain, $site->server->ip_address);
    }

    /**
     * @param  array{sha?: string, message?: string, author?: string}  $commit
     */
    public function newDeployment(Site $site, string $trigger, ?User $user, array $commit = []): Deployment
    {
        $deployment = Deployment::create([
            'site_id' => $site->id,
            'user_id' => $user?->id,
            'trigger' => $trigger,
            'status' => DeploymentStatus::Queued,
            'release' => 'pending',
            'commit_sha' => $commit['sha'] ?? null,
            'commit_message' => $commit['message'] ?? null,
            'commit_author' => $commit['author'] ?? null,
        ]);

        $deployment->update(['release' => SiteNaming::newRelease().'-'.$deployment->id]);

        return $deployment;
    }

    /**
     * The deployment a failed task ran, when a retry can still continue it: its release
     * folder is only kept on the server until the site's next deployment.
     */
    public function resumableDeployment(Site $site, Task $failed): ?Deployment
    {
        $deployment = Deployment::query()->whereKey((int) ($failed->meta['deployment_id'] ?? 0))->first();

        if ($deployment === null || $deployment->site_id !== $site->id || $deployment->status !== DeploymentStatus::Failed) {
            return null;
        }

        return $site->deployments()->max('id') === $deployment->id ? $deployment : null;
    }

    /**
     * A new deployment that carries on in the release folder of a failed one, so
     * what that run already fetched and built is used again.
     */
    public function continueDeployment(Deployment $failed, string $trigger, ?User $user): Deployment
    {
        return Deployment::create([
            'site_id' => $failed->site_id,
            'user_id' => $user?->id,
            'trigger' => $trigger,
            'status' => DeploymentStatus::Queued,
            'release' => $failed->release,
            'commit_sha' => $failed->commit_sha,
            'commit_message' => $failed->commit_message,
            'commit_author' => $failed->commit_author,
        ]);
    }

    public function token(Site $site): ?string
    {
        return $site->installation !== null ? $this->github->installationToken($site->installation) : null;
    }

    private function uniqueDatabaseName(Server $server, DatabaseEngine $engine, string $domain): string
    {
        $base = SiteNaming::databaseName($domain);
        $name = $base;
        $suffix = 1;

        while (Database::query()->where('server_id', $server->id)->where('engine', $engine)->where('name', $name)->exists()) {
            $suffix++;
            $name = substr($base, 0, 32 - strlen((string) $suffix) - 1).'_'.$suffix;
        }

        return $name;
    }
}

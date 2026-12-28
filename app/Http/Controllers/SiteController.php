<?php

namespace App\Http\Controllers;

use App\Dns\DnsProviders;
use App\Enums\DatabaseEngine;
use App\Enums\DeploymentStatus;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Http\Requests\StoreSiteRequest;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Sites\Deployer;
use App\Sites\DeployKey;
use App\Sites\Dns;
use App\Sites\SiteCreator;
use App\Sites\SiteManager;
use App\Sites\WordPress\WordPressFix;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class SiteController extends Controller
{
    public function index(): Response
    {
        $sites = Site::query()->with('server:id,name', 'deployments')->orderBy('domain')->get();
        $nginx = SiteManager::latestNginxTasks(array_values($sites->map(fn (Site $site) => $site->id)->all()));

        $sites = $sites
            ->map(fn (Site $site) => [
                ...$this->summary($site),
                'last_deployment' => ($last = $site->deployments->sortByDesc('id')->first()) ? self::deployment($last) : null,
                'compression' => $site->compression,
                'browser_cache' => $site->browser_cache,
                'nginx_task' => ($task = $nginx->get($site->id)) ? [
                    'id' => $task->id,
                    'status' => $task->status->value,
                    'finished_at' => $task->finished_at?->toIso8601String(),
                ] : null,
            ]);

        return Inertia::render('sites/index', ['sites' => $sites]);
    }

    public function create(Request $request): Response
    {
        $servers = Server::query()->where('status', ServerStatus::Active)->orderBy('name')->get()
            ->map(fn (Server $server) => [
                'id' => $server->id,
                'name' => $server->name,
                'ip_address' => $server->ip_address,
                'php' => $server->phpVersions(),
                'node' => $server->nodeVersions() !== [],
                'node_versions' => $server->nodeVersions(),
                'default_node' => $server->defaultNodeVersion(),
                'default_php' => $server->defaultPhpVersion(),
                'redis' => $server->hasSoftware('redis'),
                'databases' => array_values(array_filter(
                    array_map(fn (DatabaseEngine $e) => $server->hasSoftware($e->value) ? $e->value : null, DatabaseEngine::cases()),
                )),
            ]);

        return Inertia::render('sites/create', [
            'servers' => $servers,
            'selectedServer' => $request->integer('server') ?: null,
            'github' => [
                'configured' => GithubApp::current() !== null,
                'installations' => GithubInstallation::query()->orderBy('account_login')->get(['id', 'account_login', 'account_type', 'avatar_url']),
            ],
            'types' => array_map(fn (SiteType $type) => [
                'value' => $type->value,
                'label' => $type->label(),
                'web_directory' => $type->defaultWebDirectory(),
                'deploy_script' => $type->defaultDeployScript(),
            ], SiteType::cases()),
        ]);
    }

    public function store(StoreSiteRequest $request, SiteCreator $creator): RedirectResponse
    {
        $input = $request->validated();
        $type = SiteType::from($input['type']);

        $site = $creator->create($request->targetServer() ?? abort(422), [
            'domain' => $input['domain'],
            'aliases' => $input['aliases'] ?? [],
            'type' => $type,
            'repository' => $input['repository'] ?? null,
            'installation' => isset($input['installation_id']) ? GithubInstallation::query()->whereKey((int) $input['installation_id'])->first() : null,
            'deploy_key' => $request->deployKey(),
            'branch' => $input['branch'] ?? null,
            'php_version' => $input['php_version'] ?? null,
            'node_version' => $input['node_version'] ?? null,
            'web_directory' => $input['web_directory'] ?? $type->defaultWebDirectory(),
            'deploy_script' => $input['deploy_script'] ?? null,
            'auto_deploy' => $request->boolean('auto_deploy', true),
            'spa_fallback' => $request->boolean('spa_fallback'),
            'database' => DatabaseEngine::tryFrom((string) ($input['database'] ?? '')),
            'redis' => $request->boolean('redis'),
            'wordpress' => $type === SiteType::WordPress ? $input['wordpress'] : null,
            'wordpress_target' => $input['wordpress_target'] ?? null,
        ], $request->user());

        if (isset($input['deploy_key_id'])) {
            DeployKey::forget($input['deploy_key_id']);
        }

        return to_route('sites.show', $site);
    }

    /**
     * Where the site's domain points, who hosts its DNS, and which provider the panel can
     * change it through.
     *
     * @return array{addresses: list<string>, points_here: bool, status: string|null, aaaa: list<string>, host: array<string, mixed>|null, registration: array<string, mixed>|null, provider: array{key: string, label: string, proxies: bool}|null, suggest: array{key: string, label: string}|null, cloudflare_connected: bool}
     */
    public static function dnsInfo(Site $site, Dns $dns): array
    {
        $test = $site->hasTestDomain();
        $ip = $site->server->ip_address;
        [$host, $registration] = $test ? [null, null] : self::dnsHost($site, $dns);
        // A domain that is suspended or whose nameservers don't answer has no records to find,
        // and the system resolver can take minutes to give up on it.
        $lookup = match (true) {
            $test => null,
            ($registration['problem'] ?? null) !== null => ['a' => [], 'aaaa' => [], 'cname' => null, 'status' => 'none', 'others' => []],
            // Cached briefly, as the page reloads every few seconds while a task runs.
            default => Cache::remember(self::dnsCacheKey($site), 60, fn () => $dns->inspect($site->domain, $ip)),
        };
        $connected = DnsProviders::connected();
        $choice = $test ? ['use' => null, 'suggest' => null] : DnsProviders::choose($host, $registration, $connected);
        $provider = $choice['use'] !== null ? DnsProviders::client($choice['use']) : null;

        return [
            'addresses' => $lookup['a'] ?? [],
            'points_here' => ($lookup['status'] ?? null) === 'here',
            // here, mixed, proxied (behind Cloudflare's proxy), elsewhere or none.
            'status' => $lookup['status'] ?? null,
            'aaaa' => $lookup['aaaa'] ?? [],
            'host' => $host,
            'registration' => $registration === null ? null : [
                'domain' => $registration['domain'],
                'registrar' => $registration['registrar'],
                'registrar_url' => $registration['registrar_url'],
                'problem' => $registration['problem'],
            ],
            'provider' => $provider === null ? null : ['key' => (string) $choice['use'], 'label' => $provider->label(), 'proxies' => $provider->proxies()],
            'suggest' => $choice['suggest'] === null ? null : ['key' => $choice['suggest'], 'label' => DnsProviders::LABELS[$choice['suggest']]],
            'cloudflare_connected' => in_array('cloudflare', $connected, true),
        ];
    }

    /**
     * Who hosts the domain's DNS, and what its registry holds. The registry still answers
     * when the domain's nameservers do not, so it names the host and says why.
     *
     * @return array{0: array{zone: string, nameservers: list<string>, name: string|null, url: string|null}|null, 1: array{domain: string, registrar: string|null, registrar_url: string|null, nameservers: list<string>, name: string|null, url: string|null, problem: 'held'|'no-nameservers'|'not-answering'|null}|null}
     */
    public static function dnsHost(Site $site, Dns $dns): array
    {
        // Asked first: it is quick, and when the domain is broken it says so without the slow lookups.
        $registration = Cache::remember('dns-registration:'.$site->domain, 120, fn () => $dns->registration($site->domain));
        $fromRegistry = $registration === null || $registration['nameservers'] === [] ? null : [
            'zone' => $registration['domain'], 'nameservers' => $registration['nameservers'],
            'name' => $registration['name'], 'url' => $registration['url'],
        ];

        // Nameservers rarely change.
        $host = $registration !== null && $registration['problem'] !== null
            ? $fromRegistry
            : Cache::remember('dns-host:'.$site->domain, 600, fn () => $dns->host($site->domain)) ?? $fromRegistry;

        return [$host, $registration];
    }

    public static function dnsCacheKey(Site $site): string
    {
        return 'dns-lookup:'.$site->domain.':'.$site->server->ip_address;
    }

    public function show(Request $request, Site $site, Dns $dns): Response
    {
        $site->load('server', 'database', 'redisUser', 'daemons', 'setupTask');
        // "Load more" asks for more deployments, 20 at a time.
        $limit = max(20, min(200, (int) $request->query('deployments', 20)));
        $deployments = $site->deployments()->with('task', 'user:id,name')->latest('id')->limit($limit)->get();
        $wordpressTasks = $site->type === SiteType::WordPress
            ? $site->server->tasks()->where('meta->kind', 'wordpress')->where('meta->site_id', $site->id)->latest('id')->limit(8)->get()
            : collect();
        $retained = Deployer::retainedReleases($site);
        $active = $deployments->first(fn (Deployment $d) => $d->task !== null && ! $d->task->status->isFinished());
        // A rollback reuses an earlier release, so only the newest deployment of the live release is marked live.
        $liveId = $deployments->first(fn (Deployment $d) => $d->status === DeploymentStatus::Succeeded && $d->release === $site->current_release)?->id;

        return Inertia::render('sites/show', [
            'site' => [
                ...$this->summary($site),
                'aliases' => $site->aliases ?? [],
                'redirect_aliases' => $site->redirect_aliases,
                'repository' => $site->repository,
                'branch' => $site->branch,
                'php_version' => $site->php_version,
                'node_port' => $site->node_port,
                'node_version' => $site->type === SiteType::Node ? ($site->node_version ?? $site->server->defaultNodeVersion()) : null,
                'web_directory' => $site->web_directory,
                'deploy_script' => $site->deploy_script,
                'auto_deploy' => $site->auto_deploy,
                'wait_for_checks' => $site->wait_for_checks,
                'deploy_hook_url' => $site->deployHookUrl(),
                'auto_deploy_check' => $site->auto_deploy_check,
                'via_github_app' => $site->github_installation_id !== null,
                // The public half of the site's deploy key, to add on GitHub again if needed.
                'deploy_key' => $site->usesDeployKey() ? [
                    'public_key' => $site->deploy_key_public,
                    'add_url' => DeployKey::addUrl((string) $site->repository),
                ] : null,
                'spa_fallback' => $site->spa_fallback,
                'scheduler' => $site->scheduler,
                'ssl_status' => $site->ssl_status,
                'ssl_error' => $site->ssl_error,
                'ssl_expires_at' => $site->ssl_expires_at?->toIso8601String(),
                // The monitor's last look at the site, every five minutes.
                'uptime' => $site->uptime_checked_at !== null ? [
                    'status' => $site->uptime_status,
                    'response_ms' => $site->uptime_response_ms,
                    'error' => $site->uptime_error,
                    'checked_at' => $site->uptime_checked_at->toIso8601String(),
                ] : null,
                'current_release' => $site->current_release,
                'system_user' => $site->system_user,
                'root_path' => $site->rootPath(),
                'wordpress_target' => $site->wordpress_target,
                'wordpress_admin_user' => $site->wordpress_admin_user,
                'has_environment' => $site->type->hasEnvironment(),
                'log_sources' => SiteManager::logSources($site),
                'uses_releases' => $site->type->usesReleases(),
                'server_ip' => $site->server->ip_address,
                'server_php' => $site->server->phpVersions(),
                'server_node' => $site->server->nodeVersions(),
            ],
            // DNS lookups can be slow, so they arrive just after the page.
            'dns' => Inertia::defer(fn () => self::dnsInfo($site, $dns)),
            'setup' => in_array($site->status, [SiteStatus::Creating, SiteStatus::Failed], true) && $site->setupTask !== null
                ? TaskController::detail($site->setupTask)
                : null,
            'activeDeployment' => $active?->task !== null ? TaskController::detail($active->task) : null,
            'deployments' => $deployments->map(fn (Deployment $d) => [
                ...self::deployment($d),
                'can_rollback' => $d->status === DeploymentStatus::Succeeded
                    && $d->rollback_of_id === null
                    && $d->release !== $site->current_release
                    && in_array($d->release, $retained, true),
                'live' => $d->id === $liveId,
            ]),
            'deploymentsTotal' => $site->deployments()->count(),
            'wordpressFixes' => $site->type === SiteType::WordPress
                ? array_map(fn (WordPressFix $fix) => $fix->toArray(), WordPressFix::cases())
                : [],
            'wordpressTasks' => $wordpressTasks->map(fn (Task $task) => TaskController::summary($task))->values(),
            // The newest fix run, with its log, so it can be followed live on the WordPress tab.
            'wordpressTask' => ($latest = $wordpressTasks->first()) !== null ? TaskController::detail($latest) : null,
            'database' => $site->database !== null
                ? [...$site->database->only('id', 'name', 'username', 'status'), 'engine' => $site->database->engine->label()]
                : null,
            'redis' => $site->redisUser !== null
                ? $site->redisUser->only('username', 'prefix', 'database', 'cache_database', 'status')
                : null,
            'redisAvailable' => $site->type->supportsRedis() && $site->server->hasSoftware('redis'),
            // The first site to get Redis on a server turns on Redis passwords there.
            'redisFirstOnServer' => ! $site->server->redisUsers()->exists(),
            'daemons' => $site->daemons->map->only('id', 'command', 'processes', 'status'),
            'commands' => $commands = SiteManager::recentCommands($site),
            // The newest command's output is shown on the Commands tab, live while it runs.
            'latestCommand' => $commands !== [] ? [
                ...TaskController::detail(Task::query()->findOrFail((int) $commands[0]['id'])),
                'command' => $commands[0]['command'],
            ] : null,
            'recentTasks' => $site->server->tasks()->where('meta->site_id', $site->id)->latest('id')->limit(6)->get()
                ->map(fn ($task) => TaskController::summary($task)),
        ]);
    }

    public function destroy(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $input = $request->validate([
            'confirm_domain' => ['required', 'string', 'in:'.$site->domain],
            'delete_database' => ['boolean'],
        ], ['confirm_domain.in' => 'Type the domain exactly to confirm.']);

        abort_if($site->status === SiteStatus::Deleting, 409, 'This site is already being deleted.');

        $manager->delete($site, (bool) ($input['delete_database'] ?? false), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Deleting {$site->domain}. It disappears from the list when the server is cleaned up."]);

        return to_route('sites.index');
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Site $site): array
    {
        return [
            'id' => $site->id,
            'domain' => $site->domain,
            'url' => $site->url(),
            'type' => $site->type->value,
            'type_label' => $site->type->label(),
            'status' => $site->status->value,
            'repository' => $site->repository,
            'branch' => $site->branch,
            'ssl' => $site->ssl_status === 'issued',
            'is_test_domain' => $site->hasTestDomain(),
            'server' => $site->server?->only('id', 'name'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function deployment(Deployment $deployment): array
    {
        $taskStatus = $deployment->task?->status;

        return [
            'id' => $deployment->id,
            'trigger' => $deployment->trigger,
            'status' => $deployment->status === DeploymentStatus::Queued && $taskStatus === TaskStatus::Running
                ? 'running'
                : $deployment->status->value,
            'release' => $deployment->release,
            'commit_sha' => $deployment->commit_sha,
            'commit_message' => $deployment->commit_message,
            'commit_author' => $deployment->commit_author,
            'note' => $deployment->note,
            'task_id' => $deployment->task_id,
            'user' => $deployment->user?->name,
            'created_at' => $deployment->created_at?->toIso8601String(),
            'finished_at' => $deployment->task?->finished_at?->toIso8601String(),
            'started_at' => $deployment->task?->started_at?->toIso8601String(),
        ];
    }
}

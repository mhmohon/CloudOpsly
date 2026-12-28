<?php

namespace App\Sites;

use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Http\Controllers\TaskController;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Servers\Remote;
use App\Ssh\SshConnector;
use App\Tasks\TaskCallback;
use Illuminate\Support\Collection;

/**
 * Changes to an existing site: SSL, Nginx, environment, daemons, scheduler, deletion.
 */
class SiteManager
{
    /** How much of a log is shown: the last lines, and never more than the last bytes. */
    public const LOG_LINES = 300;

    public const LOG_BYTES = 256 * 1024;

    public function __construct(private SshConnector $ssh) {}

    public function issueSsl(Site $site, ?User $user = null): Task
    {
        $site->update(['ssl_status' => 'pending', 'ssl_error' => null]);

        return $this->queue($site, 'Issue SSL for '.$site->domain, SiteScripts::ssl($site), SslFinished::class, 'ssl', $user, serverLock: true);
    }

    /**
     * Move the site to another domain, such as from its test domain to the real one.
     * The site keeps its old domain until the server has switched over.
     */
    public function changeDomain(Site $site, string $domain, ?User $user = null): Task
    {
        $oldDomain = $site->domain;
        // Pin the folder to its current name before the domain changes.
        $site->update(['directory' => $site->directoryName()]);

        $next = clone $site;
        $next->domain = $domain;
        $next->aliases = array_values(array_diff($site->aliases ?? [], [$domain]));
        $next->ssl_status = 'none';

        return Task::queue(
            server: $site->server,
            name: "Change domain of {$oldDomain} to {$domain}",
            script: SiteScripts::changeDomain($next, $oldDomain),
            onFinish: DomainChanged::class,
            meta: ['kind' => 'domain', 'site_id' => $site->id, 'domain' => $domain, 'old_domain' => $oldDomain],
            timeout: 900,
            user: $user,
        );
    }

    /**
     * Rewrite the Nginx config after a setting that affects it changed.
     */
    public function updateNginx(Site $site, ?User $user = null): Task
    {
        return $this->queue($site, 'Update Nginx for '.$site->domain, SiteScripts::nginx($site), null, 'nginx', $user, serverLock: true);
    }

    /**
     * The newest Nginx task of each site, keyed by site id.
     *
     * @param  list<int>  $siteIds
     * @return Collection<int, Task>
     */
    public static function latestNginxTasks(array $siteIds): Collection
    {
        return Task::query()
            ->where('meta->kind', 'nginx')
            ->whereIn('meta->site_id', $siteIds)
            ->orderBy('id')
            ->get(['id', 'server_id', 'status', 'meta', 'created_at', 'finished_at'])
            ->toBase()
            ->keyBy(fn (Task $task) => (int) ($task->meta['site_id'] ?? 0));
    }

    /**
     * Serve new aliases on a site with HTTPS: rewrite Nginx and reissue the certificate so it covers
     * them too. A certificate that cannot be issued (an alias whose DNS does not point here yet)
     * leaves the old one in use, so the site's own HTTPS status does not change.
     */
    public function updateAliases(Site $site, ?User $user = null): Task
    {
        return $this->queue($site, 'Update domains and SSL for '.$site->domain, SiteScripts::aliases($site), null, 'nginx', $user, serverLock: true);
    }

    /**
     * Read the shared .env straight from the server.
     */
    public function readEnvironment(Site $site): string
    {
        $session = $this->ssh->connect($site->server);

        try {
            [$code, $output] = Remote::capture($session, 'cat '.escapeshellarg($site->rootPath().'/shared/.env').' 2>/dev/null || true', 15);
        } finally {
            $session->disconnect();
        }

        return $code === 0 ? $output : '';
    }

    /**
     * Run a command the user typed on the site, as the site user. It waits for any
     * deploy of the site to finish first, since both use the site's lock.
     */
    public function runCommand(Site $site, string $command, ?User $user = null): Task
    {
        return Task::queue(
            server: $site->server,
            name: 'Run command on '.$site->domain,
            script: SiteScripts::command($site, $command),
            lockKey: $site->lockKey(),
            meta: ['kind' => 'command', 'site_id' => $site->id, 'command' => $command],
            timeout: 900,
            user: $user,
        );
    }

    /**
     * The commands run on a site, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recentCommands(Site $site, int $limit = 10): array
    {
        return array_values(Task::query()
            ->where('server_id', $site->server_id)
            ->where('meta->kind', 'command')
            ->where('meta->site_id', $site->id)
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (Task $task) => [
                ...TaskController::summary($task),
                'command' => (string) ($task->meta['command'] ?? ''),
            ])
            ->all());
    }

    /**
     * The logs a site's page can show, first the one most likely to explain an error.
     *
     * @return list<array{key: string, label: string}>
     */
    public static function logSources(Site $site): array
    {
        $app = match ($site->type) {
            SiteType::Laravel => 'Laravel log',
            SiteType::Node => 'App output',
            SiteType::WordPress => 'WordPress debug log',
            default => null,
        };

        return [
            ...($app !== null ? [['key' => 'app', 'label' => $app]] : []),
            ['key' => 'nginx', 'label' => 'Nginx errors'],
        ];
    }

    /**
     * Read the end of one of the site's logs straight from the server.
     *
     * @return array{source: string, path: string, exists: bool, contents: string, latest_error: array{at: string, messages: list<string>}|null}
     */
    public function readLog(Site $site, string $source): array
    {
        $root = escapeshellarg($site->rootPath());

        $bash = match (true) {
            $source === 'app' && $site->type === SiteType::Node => sprintf(
                'echo "::file:: journalctl -u site-%1$s"; journalctl -u %2$s -n %3$d --no-pager -o short-iso 2>&1 || true',
                $site->system_user, escapeshellarg('site-'.$site->system_user), self::LOG_LINES,
            ),
            // Laravel writes laravel.log, or one file per day: the newest is the one to read.
            $source === 'app' && $site->type === SiteType::Laravel => "f=\$(ls -t {$root}/shared/storage/logs/*.log 2>/dev/null | head -n 1 || true)\n".self::tail(),
            $source === 'app' && $site->type === SiteType::WordPress => "f={$root}/public/wp-content/debug.log\n".self::tail(),
            default => 'f='.escapeshellarg('/var/log/nginx/'.$site->domain.'.error.log')."\n".self::tail(),
        };

        // Logs belong to the site user or root, so a non-root SSH user reads them through sudo.
        if ($site->server->ssh_user !== 'root') {
            $bash = 'sudo -n bash -c '.escapeshellarg($bash);
        }

        $session = $this->ssh->connect($site->server);

        try {
            [, $output] = Remote::capture($session, $bash, 20);
        } finally {
            $session->disconnect();
        }

        // Colour codes and invalid bytes would garble the page and break the JSON response.
        $output = mb_scrub((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output), 'UTF-8');
        [$first, $contents] = array_pad(explode("\n", $output, 2), 2, '');
        $exists = str_starts_with($first, '::file:: ');
        $path = trim((string) preg_replace('/^::(file|missing)::/', '', $first));

        return [
            'source' => $source,
            'path' => $path,
            'exists' => $exists,
            'contents' => $exists ? rtrim($contents, "\n") : '',
            'latest_error' => $exists ? self::latestError($contents) : null,
        ];
    }

    /**
     * The errors a Laravel or Monolog log recorded at its newest error's time, without stack
     * traces, in the order they happened. One failing request often logs its cause and then
     * follow-on errors (such as "headers already sent"), so the first one is usually the cause.
     *
     * @return array{at: string, messages: list<string>}|null
     */
    public static function latestError(string $log): ?array
    {
        $pattern = '/^\[([^\]]+)\] [\w-]+\.(?:ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m';
        preg_match_all($pattern, $log, $matches, PREG_SET_ORDER);

        $at = end($matches)[1] ?? null;
        if ($at === null) {
            return null;
        }

        $messages = [];
        foreach ($matches as [, $time, $message]) {
            if ($time === $at) {
                // The context after the message repeats it with the whole stack trace.
                $message = trim((string) preg_replace('/\s+\{"(exception|userId)".*$/', '', $message));
                $messages[] = mb_strimwidth($message, 0, 500, '…');
            }
        }

        return ['at' => $at, 'messages' => array_slice(array_values(array_unique($messages)), 0, 3)];
    }

    /**
     * Print the end of the file in $f, after a line naming it, or a line saying it is missing.
     */
    private static function tail(): string
    {
        return sprintf(
            'if [ -n "$f" ] && [ -f "$f" ]; then echo "::file:: $f"; tail -c %d "$f" | tail -n %d; else echo "::missing:: $f"; fi',
            self::LOG_BYTES, self::LOG_LINES,
        );
    }

    public function writeEnvironment(Site $site, string $contents, ?User $user = null, bool $clearCaches = true, bool $cacheConfig = true): Task
    {
        // After a failed setup the save shares the server's lock with the setup task,
        // so a retry started right after it always sees the saved file.
        $beforeRetry = $site->status === SiteStatus::Failed;

        return $this->queue($site, 'Update environment for '.$site->domain, SiteScripts::environment($site, $contents, $clearCaches, $cacheConfig), null, 'environment', $user, serverLock: $beforeRetry);
    }

    public function syncDaemons(Site $site, ?User $user = null): Task
    {
        return $this->queue($site, 'Update background processes for '.$site->domain, SiteScripts::daemons($site), DaemonsFinished::class, 'daemons', $user);
    }

    public function setScheduler(Site $site, bool $enabled, ?User $user = null): Task
    {
        $site->update(['scheduler' => $enabled]);

        return $this->queue($site, ($enabled ? 'Turn on' : 'Turn off').' scheduler for '.$site->domain, SiteScripts::scheduler($site, $enabled), null, 'scheduler', $user);
    }

    public function delete(Site $site, bool $deleteDatabase, ?User $user = null): Task
    {
        $site->update(['status' => SiteStatus::Deleting]);
        $database = $deleteDatabase ? $site->database : null;

        return Task::queue(
            server: $site->server,
            name: 'Delete '.$site->domain,
            script: SiteScripts::delete($site, $database),
            onFinish: SiteDeleted::class,
            meta: ['kind' => 'site-delete', 'site_id' => $site->id, 'database_id' => $database?->id],
            timeout: 600,
            user: $user,
        );
    }

    /**
     * @param  class-string<TaskCallback>|null  $onFinish
     */
    private function queue(Site $site, string $name, Script $script, ?string $onFinish, string $kind, ?User $user, bool $serverLock = false): Task
    {
        return Task::queue(
            server: $site->server,
            name: $name,
            script: $script,
            lockKey: $serverLock ? null : $site->lockKey(),
            onFinish: $onFinish,
            meta: ['kind' => $kind, 'site_id' => $site->id],
            timeout: 600,
            user: $user,
        );
    }
}

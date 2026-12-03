<?php

namespace App\Sites\WordPress;

use App\Enums\SiteType;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Servers\Remote;
use App\Sites\SiteScripts;
use App\Ssh\SshConnector;
use InvalidArgumentException;

/**
 * Reads how a WordPress site is doing, names what is wrong with it, and queues the fixes.
 *
 * Every wp-cli call made to inspect or repair runs with --skip-plugins --skip-themes,
 * so a plugin that crashes the site cannot also stop the panel from fixing it.
 */
class WordPressDoctor
{
    /** A plugin or theme folder name, as wp-cli lists it. */
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,99}$/i';

    public const PLUGIN_ACTIONS = ['activate', 'deactivate', 'update'];

    public function __construct(private SshConnector $ssh) {}

    /**
     * The site's WordPress state, read live from the server, and the problems found in it.
     *
     * @return array<string, mixed>
     */
    public function inspect(Site $site): array
    {
        $this->ensureWordPress($site);

        $bash = Script::render('scripts.sites.wordpress-status', SiteScripts::base($site))->contents;
        if ($site->server->ssh_user !== 'root') {
            $bash = 'sudo -n bash -c '.escapeshellarg($bash);
        }

        $session = $this->ssh->connect($site->server);

        try {
            [, $output] = Remote::capture($session, $bash, 60);
        } finally {
            $session->disconnect();
        }

        $state = self::parse($site, $output);

        return [...$state, 'issues' => self::issues($site, $state)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function parse(Site $site, string $output): array
    {
        $output = mb_scrub((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output), 'UTF-8');
        $values = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^::([a-z_]+):: ?(.*)$/', $line, $match)) {
                $values[$match[1]] = trim($match[2]);
            }
        }

        $json = fn (string $key) => json_decode($values[$key] ?? '', true);

        $packages = fn (mixed $list) => array_values(array_map(fn (array $item) => [
            'name' => (string) ($item['name'] ?? ''),
            'title' => html_entity_decode(strip_tags((string) ($item['title'] ?? $item['name'] ?? '')), ENT_QUOTES),
            'status' => (string) ($item['status'] ?? 'inactive'),
            'version' => (string) ($item['version'] ?? ''),
            'update' => ($item['update'] ?? 'none') === 'available',
            'update_version' => ($item['update_version'] ?? '') !== '' ? (string) $item['update_version'] : null,
        ], array_filter(is_array($list) ? $list : [], 'is_array')));

        $coreUpdates = $json('core_updates');
        $latest = is_array($coreUpdates) && isset($coreUpdates[0]['version']) ? (string) $coreUpdates[0]['version'] : null;
        $safeMode = $json('safe_mode');

        return [
            'installed' => ($values['installed'] ?? 'no') === 'yes',
            'version' => ($values['version'] ?? '') !== '' ? $values['version'] : null,
            'core_update' => $latest,
            'plugins' => $packages($json('plugins')),
            'themes' => $packages($json('themes')),
            'debug' => in_array(strtolower($values['debug'] ?? ''), ['true', '1'], true),
            'maintenance' => ($values['maintenance'] ?? 'no') === 'yes',
            'foreign_files' => (int) ($values['foreign_files'] ?? 0),
            'safe_mode_plugins' => is_array($safeMode) ? array_values(array_map('strval', $safeMode)) : null,
            'http_status' => (int) ($values['http'] ?? 0),
            'fatal' => self::fatal($site, $values['fatal'] ?? ''),
            'object_cache' => ($values['object_cache'] ?? 'no') === 'yes',
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * What is wrong, worst first, each with the fix that deals with it.
     *
     * @param  array<string, mixed>  $state
     * @return list<array{id: string, severity: 'critical'|'warning'|'info', title: string, detail: string, fix: string|null, plugin: string|null}>
     */
    public static function issues(Site $site, array $state): array
    {
        $issues = [];

        $fatal = $state['fatal'];
        $code = $state['http_status'];

        if (! $state['installed']) {
            $issues[] = self::issue('not-installed', 'critical', 'WordPress could not be loaded',
                'wp-cli could not read the site. The database may be down, or wp-config.php or core files may be damaged.',
                WordPressFix::CoreFiles);
        }

        if ($state['maintenance']) {
            $issues[] = self::issue('maintenance', 'critical', 'Stuck in maintenance mode',
                'Visitors see "Briefly unavailable for scheduled maintenance". An update stopped before it could finish.',
                WordPressFix::Maintenance);
        }

        if ($code >= 500 || $code === 0) {
            $what = $code === 0 ? 'The home page did not answer' : "The home page returns HTTP {$code}";
            if ($fatal !== null && $fatal['plugin'] !== null) {
                $issues[] = self::issue('down', 'critical', $what, "The plugin \"{$fatal['plugin']}\" caused a fatal error: {$fatal['message']}", null, $fatal['plugin']);
            } else {
                $issues[] = self::issue('down', 'critical', $what,
                    $fatal !== null ? "Last fatal error: {$fatal['message']}" : 'Turning off all plugins finds out whether one of them is the cause.',
                    WordPressFix::SafeMode);
            }
        } elseif ($fatal !== null) {
            $issues[] = self::issue('fatal', 'warning', 'A PHP fatal error was logged',
                ($fatal['at'] !== null ? "{$fatal['at']}: " : '').$fatal['message'],
                $fatal['plugin'] === null ? WordPressFix::Cache : null, $fatal['plugin']);
        }

        if ($state['foreign_files'] > 0) {
            $count = $state['foreign_files'] >= 1000 ? '1,000 or more' : number_format($state['foreign_files']);
            $issues[] = self::issue('permissions', 'warning', 'Files with the wrong owner',
                "{$count} files are not owned by {$site->system_user}, so WordPress cannot update or upload over them.",
                WordPressFix::Permissions);
        }

        if ($state['debug'] && ! $site->hasTestDomain()) {
            $issues[] = self::issue('debug', 'warning', 'Debug mode is on',
                'WP_DEBUG is on for a live site. It slows the site and can show error details to visitors.',
                WordPressFix::DebugOff);
        }

        if ($state['safe_mode_plugins'] !== null) {
            $count = count($state['safe_mode_plugins']);
            $issues[] = self::issue('safe-mode', 'info', 'Plugins are switched off',
                "Safe mode turned off {$count} ".($count === 1 ? 'plugin' : 'plugins').'. Turn them back on once the site works.',
                WordPressFix::RestorePlugins);
        }

        if ($state['core_update'] !== null) {
            $issues[] = self::issue('core-update', 'warning', "WordPress {$state['core_update']} is available",
                'This site runs '.($state['version'] ?? 'an older version').'. Updates often fix security holes.',
                WordPressFix::UpdateCore);
        }

        $plugins = array_filter($state['plugins'], fn ($p) => $p['update']);
        if ($plugins !== []) {
            $names = implode(', ', array_slice(array_column($plugins, 'title'), 0, 3)).(count($plugins) > 3 ? ' and '.(count($plugins) - 3).' more' : '');
            $issues[] = self::issue('plugin-updates', 'warning', count($plugins).' plugin '.(count($plugins) === 1 ? 'update' : 'updates'), $names, WordPressFix::UpdatePlugins);
        }

        $themes = array_filter($state['themes'], fn ($t) => $t['update']);
        if ($themes !== []) {
            $issues[] = self::issue('theme-updates', 'info', count($themes).' theme '.(count($themes) === 1 ? 'update' : 'updates'),
                implode(', ', array_column($themes, 'title')), WordPressFix::UpdateThemes);
        }

        $rank = ['critical' => 0, 'warning' => 1, 'info' => 2];
        usort($issues, fn ($a, $b) => $rank[$a['severity']] <=> $rank[$b['severity']]);

        return $issues;
    }

    /**
     * @param  'critical'|'warning'|'info'  $severity
     * @return array{id: string, severity: 'critical'|'warning'|'info', title: string, detail: string, fix: string|null, plugin: string|null}
     */
    private static function issue(string $id, string $severity, string $title, string $detail, ?WordPressFix $fix = null, ?string $plugin = null): array
    {
        return ['id' => $id, 'severity' => $severity, 'title' => $title, 'detail' => $detail, 'fix' => $fix?->value, 'plugin' => $plugin];
    }

    /**
     * Queue one task that runs the given fixes in a sensible order, then checks the site.
     *
     * @param  list<WordPressFix>  $fixes
     * @param  list<string>  $deactivate  plugin slugs to turn off first
     */
    public function fix(Site $site, array $fixes, array $deactivate = [], ?User $user = null): Task
    {
        $this->ensureWordPress($site);

        $fixes = array_values(array_filter(WordPressFix::cases(), fn ($case) => in_array($case, $fixes, true)));
        if (in_array(WordPressFix::DebugOn, $fixes, true) && in_array(WordPressFix::DebugOff, $fixes, true)) {
            throw new InvalidArgumentException('Debug logging cannot be turned on and off in one run.');
        }

        $actions = array_map(fn (string $slug) => ['key' => 'plugin-deactivate', 'plugin' => $this->slug($slug)], array_values(array_unique($deactivate)));
        if (array_filter($fixes, fn ($f) => $f->backsUpFirst()) !== []) {
            $actions[] = ['key' => 'backup', 'plugin' => null];
        }
        foreach ($fixes as $fix) {
            $actions[] = ['key' => $fix->value, 'plugin' => null];
        }

        if ($actions === []) {
            throw new InvalidArgumentException('Choose at least one fix.');
        }

        $names = [
            ...array_map(fn ($slug) => "turn off {$slug}", $deactivate),
            ...array_map(fn ($fix) => lcfirst($fix->label()), $fixes),
        ];
        $name = $fixes === [WordPressFix::HealthCheck] && $deactivate === []
            ? 'WordPress health check on '.$site->domain
            : 'WordPress: '.ucfirst(implode(', ', $names)).' on '.$site->domain;

        return $this->queue($site, mb_strimwidth($name, 0, 250, '…'), $actions, [
            'fixes' => array_map(fn ($f) => $f->value, $fixes),
            'plugins' => $deactivate,
        ], $user);
    }

    /**
     * Activate, deactivate or update one plugin.
     */
    public function plugin(Site $site, string $slug, string $action, ?User $user = null): Task
    {
        $this->ensureWordPress($site);
        $slug = $this->slug($slug);
        if (! in_array($action, self::PLUGIN_ACTIONS, true)) {
            throw new InvalidArgumentException("Unknown plugin action [{$action}].");
        }

        $actions = $action === 'update'
            ? [['key' => 'backup', 'plugin' => null], ['key' => 'plugin-update', 'plugin' => $slug]]
            : [['key' => 'plugin-'.$action, 'plugin' => $slug]];

        $verb = ['activate' => 'Turn on', 'deactivate' => 'Turn off', 'update' => 'Update'][$action];

        return $this->queue($site, "WordPress: {$verb} plugin {$slug} on {$site->domain}", $actions, ['plugin' => $slug, 'action' => $action], $user);
    }

    /**
     * @param  list<array{key: string, plugin: string|null}>  $actions
     * @param  array<string, mixed>  $meta
     */
    private function queue(Site $site, string $name, array $actions, array $meta, ?User $user): Task
    {
        $script = Script::render('scripts.sites.wordpress-fix', [
            ...SiteScripts::base($site),
            // Slugs are checked against SLUG_PATTERN above, so they are plain words.
            'actions' => array_map(fn ($a) => ['key' => Script::raw($a['key']), 'plugin' => $a['plugin'] === null ? null : Script::raw($a['plugin'])], $actions),
        ]);

        return Task::queue(
            server: $site->server,
            name: $name,
            script: $script,
            lockKey: $site->lockKey(),
            meta: ['kind' => 'wordpress', 'site_id' => $site->id, ...$meta],
            timeout: 1800,
            user: $user,
        );
    }

    /**
     * The newest PHP fatal error in the logs, and the plugin it came from when the path names one.
     *
     * @return array{at: string|null, message: string, plugin: string|null}|null
     */
    private static function fatal(Site $site, string $line): ?array
    {
        if ($line === '' || ! str_contains($line, 'PHP Fatal error')) {
            return null;
        }

        preg_match('/^\[([^\]]+)\]/', $line, $at);
        $message = trim((string) preg_replace('/^.*?PHP Fatal error:\s*/', '', $line));
        $message = trim((string) preg_replace('/,\s*client:.*$/', '', $message));
        preg_match('#/wp-content/plugins/([^/\s]+)/#', $line, $plugin);
        $slug = isset($plugin[1]) && preg_match(self::SLUG_PATTERN, $plugin[1]) === 1 ? $plugin[1] : null;

        return ['at' => $at[1] ?? null, 'message' => mb_strimwidth($message, 0, 400, '…'), 'plugin' => $slug];
    }

    private function slug(string $slug): string
    {
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new InvalidArgumentException("[{$slug}] is not a plugin name.");
        }

        return $slug;
    }

    private function ensureWordPress(Site $site): void
    {
        if ($site->type !== SiteType::WordPress) {
            throw new InvalidArgumentException('Only WordPress sites have WordPress tools.');
        }
    }
}

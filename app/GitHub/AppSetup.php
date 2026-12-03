<?php

namespace App\GitHub;

use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * Creates a workspace's GitHub App from a manifest and keeps its installations in sync.
 */
class AppSetup
{
    /**
     * What the App may do: read code to deploy it, read CI results to wait for them,
     * and write commit statuses and deployments to show each deploy's result on GitHub.
     */
    public const PERMISSIONS = [
        'contents' => 'read',
        'metadata' => 'read',
        'checks' => 'read',
        'statuses' => 'write',
        'deployments' => 'write',
    ];

    public function __construct(private GitHubClient $github) {}

    /**
     * The manifest GitHub uses to pre-fill the new App.
     *
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $panel = Setting::publicUrl() ?? rtrim((string) config('app.url'), '/');

        $manifest = [
            'name' => Str::limit(config('app.name').' '.Str::lower(Str::random(5)), 34, ''),
            'url' => $panel,
            'description' => 'Private app for '.config('app.name').': reads repositories to deploy them and receives push events.',
            'public' => false,
            'redirect_url' => $panel.'/settings/github/callback',
            'setup_url' => $panel.'/settings/github/installed',
            'setup_on_update' => true,
            'default_permissions' => self::PERMISSIONS,
        ];

        // GitHub refuses a webhook it cannot reach, even an inactive one, so a panel on
        // localhost gets an app without one. Deploy buttons still work; pushes do not.
        if (self::reachable($panel)) {
            $manifest['hook_attributes'] = ['url' => $panel.'/webhooks/github', 'active' => true];
            $manifest['default_events'] = ['push', 'check_suite', 'status'];
        }

        return $manifest;
    }

    /**
     * Whether GitHub could plausibly reach this address: not localhost, a private IP or a local-only name.
     */
    public static function reachable(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '' || $host === 'localhost' || preg_match('/\.(localhost|local|test|internal|lan|home\.arpa)$/', $host)) {
            return false;
        }

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return str_contains($host, '.');
    }

    /**
     * Where the browser posts the manifest: a personal account or an organisation.
     */
    public static function registrationUrl(?string $organization, string $state): string
    {
        $base = $organization === null || $organization === ''
            ? 'https://github.com/settings/apps/new'
            : 'https://github.com/organizations/'.rawurlencode($organization).'/settings/apps/new';

        return $base.'?state='.rawurlencode($state);
    }

    public function complete(string $code): GithubApp
    {
        $app = $this->github->convertManifest($code);
        // An app made without a webhook gets its secret later, when a public URL is saved.
        $hasWebhook = self::reachable(Setting::publicUrl() ?? (string) config('app.url'));

        return GithubApp::create([
            'app_id' => $app['id'],
            'slug' => $app['slug'],
            'name' => $app['name'],
            'client_id' => $app['client_id'],
            'client_secret' => $app['client_secret'],
            'private_key' => $app['pem'],
            'webhook_secret' => $hasWebhook ? (string) ($app['webhook_secret'] ?? '') : '',
            'owner_login' => $app['owner']['login'] ?? '',
            'html_url' => $app['html_url'],
        ]);
    }

    /**
     * Permissions the App asks for that an installation has not been granted, by name.
     *
     * @return list<string>
     */
    public static function missingPermissions(GithubInstallation $installation): array
    {
        $missing = [];

        foreach (self::PERMISSIONS as $permission => $level) {
            if (! $installation->can($permission, $level)) {
                $missing[] = $permission;
            }
        }

        return $missing;
    }

    /**
     * The App's permissions page on GitHub, where new permissions are added to an App made before them.
     */
    public static function permissionsUrl(GithubApp $app): string
    {
        $ownedByOrganization = GithubInstallation::query()->inWorkspace((int) $app->workspace_id)
            ->where('account_login', $app->owner_login)
            ->where('account_type', 'Organization')
            ->exists();

        return $ownedByOrganization
            ? 'https://github.com/organizations/'.rawurlencode($app->owner_login).'/settings/apps/'.rawurlencode($app->slug).'/permissions'
            : 'https://github.com/settings/apps/'.rawurlencode($app->slug).'/permissions';
    }

    public static function installUrl(GithubApp $app): string
    {
        return 'https://github.com/apps/'.rawurlencode($app->slug).'/installations/new';
    }

    /**
     * Replace the stored installations with GitHub's current list.
     */
    public function syncInstallations(GithubApp $app): int
    {
        $seen = [];

        foreach ($this->github->appInstallations($app) as $installation) {
            $seen[] = (int) $installation['id'];

            GithubInstallation::query()->withoutGlobalScope('workspace')->updateOrCreate(
                ['installation_id' => (int) $installation['id']],
                [
                    'workspace_id' => $app->workspace_id,
                    'account_login' => (string) ($installation['account']['login'] ?? 'unknown'),
                    'account_type' => (string) ($installation['account']['type'] ?? 'User'),
                    'avatar_url' => $installation['account']['avatar_url'] ?? null,
                    'repository_selection' => $installation['repository_selection'] ?? null,
                    'permissions' => is_array($installation['permissions'] ?? null) ? $installation['permissions'] : null,
                ],
            );

            // A token made before new permissions were accepted does not carry them.
            GitHubClient::forgetInstallationToken((int) $installation['id']);
        }

        GithubInstallation::query()->inWorkspace((int) $app->workspace_id)->whereNotIn('installation_id', $seen)->delete();
        GitHubClient::forgetRepositories((int) $app->workspace_id);

        return count($seen);
    }
}

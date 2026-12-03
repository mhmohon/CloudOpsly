<?php

namespace App\Sites;

use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Models\Alert;
use App\Models\GithubApp;
use App\Models\Setting;
use App\Models\Site;
use App\Monitoring\Alerts;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Checks, link by link, that a push to a site's branch would reach the panel and be deployed:
 * the GitHub App, where its webhook points, its access to the repository, the branch, whether
 * GitHub's last delivery got through, and the site's own setting.
 *
 * @phpstan-type Item array{label: string, status: 'ok'|'warning'|'failed', detail: string}
 * @phpstan-type Result array{passed: bool, checked_at: string, items: list<Item>}
 */
class AutoDeployCheck
{
    public function __construct(private GitHubClient $github, private Alerts $alerts) {}

    public static function alertKey(Site $site): string
    {
        return "site:{$site->id}:auto-deploy";
    }

    /**
     * Check, keep the result for the site page, and open or resolve the site's alert.
     *
     * @return Result
     */
    public function record(Site $site): array
    {
        $result = $this->run($site);
        $site->forceFill(['auto_deploy_check' => $result])->save();

        $failed = array_filter($result['items'], fn (array $item) => $item['status'] === 'failed');

        if ($failed === []) {
            $this->alerts->resolve(self::alertKey($site));
        } else {
            $this->alerts->raise(self::alertKey($site), 'auto-deploy', Alert::WARNING,
                "Pushes to {$site->domain} will not deploy",
                implode(' ', array_map(fn (array $item) => $item['detail'], $failed))
                    .' Until this is fixed, deploy with the Deploy button.',
                site: $site);
        }

        return $result;
    }

    /**
     * @return Result
     */
    public function run(Site $site): array
    {
        $items = [];
        $repository = (string) $site->repository;
        $expected = Setting::panelUrl().'/webhooks/github';
        $app = GithubApp::forWorkspace((int) $site->server->workspace_id);

        if ($app === null || $app->webhook_secret === '') {
            $items[] = self::item('GitHub App', 'failed', $app === null
                ? 'No GitHub App is connected, so GitHub has nowhere to send pushes. Connect one in Settings → GitHub.'
                : 'The GitHub App has no webhook, so GitHub sends it no pushes. Save the panel\'s public URL in Settings → GitHub to add one.');

            return self::result($items);
        }

        try {
            $url = $this->github->webhookUrl($app);
            $events = $this->github->appEvents($app);

            $items[] = match (true) {
                rtrim($url, '/') !== $expected => self::item('Webhook address', 'failed',
                    'GitHub sends pushes to '.($url !== '' ? $url : 'no address')." instead of {$expected}. Save the panel's public URL again in Settings → GitHub to update it."),
                ! in_array('push', $events, true) => self::item('Push events', 'failed',
                    'The GitHub App is not subscribed to push events. In the App\'s settings on GitHub, tick Push under Subscribe to events.'),
                default => self::item('Webhook', 'ok', "GitHub sends pushes to {$expected}."),
            };
        } catch (GitHubException $e) {
            $items[] = self::item('GitHub App', 'failed', 'The panel could not read the GitHub App\'s settings. '.$e->getMessage());

            return self::result($items);
        }

        $installation = $site->installation;

        if ($installation === null) {
            $items[] = self::item('Repository access', 'failed',
                "{$repository} was connected without the GitHub App, so GitHub does not tell the panel about its pushes. Connect the repository through the App, or deploy with the deploy hook.");

            return self::result($items);
        }

        try {
            $this->github->repository($repository, $installation);
            $items[] = self::item('Repository access', 'ok', "The GitHub App can read {$repository}.");
        } catch (GitHubException $e) {
            $items[] = self::item('Repository access', 'failed', $e->getMessage());

            return self::result($items);
        }

        try {
            $head = $this->github->latestCommit($repository, (string) $site->branch, $installation);
            $items[] = self::item('Branch', 'ok', "{$site->branch} is at ".substr($head['sha'], 0, 7).'.');
        } catch (GitHubException) {
            $items[] = self::item('Branch', 'failed', "{$repository} has no branch called {$site->branch}. Pick the right branch above.");
        }

        try {
            $items[] = self::lastDelivery($this->github->webhookDeliveries($app), $expected);
        } catch (GitHubException $e) {
            $items[] = self::item('Last delivery', 'warning', 'The panel could not read GitHub\'s recent deliveries. '.$e->getMessage());
        }

        $items[] = $site->auto_deploy
            ? self::item('Auto deploy', 'ok', "Pushes to {$site->branch} are deployed".($site->wait_for_checks ? ' once their GitHub checks pass.' : '.'))
            : self::item('Auto deploy', 'warning', "Turned off, so pushes to {$site->branch} are not deployed. Tick \"Deploy on every push\" above to turn it on.");

        return self::result($items);
    }

    /**
     * Whether GitHub's newest delivery reached the panel. Every event the App sends uses the
     * same webhook, so any recent delivery shows whether a push would get through.
     *
     * @param  list<array{event: string, status: string, status_code: int, delivered_at: string}>  $deliveries
     * @return Item
     */
    private static function lastDelivery(array $deliveries, string $expected): array
    {
        $last = $deliveries[0] ?? null;

        if ($last === null) {
            return self::item('Last delivery', 'warning',
                'GitHub has not sent the panel anything yet. If a push does not deploy, check that the webhook is ticked Active in the GitHub App\'s settings.');
        }

        $code = $last['status_code'];
        $what = "GitHub's last delivery, a {$last['event']} event ".self::ago($last['delivered_at']);

        if ($code >= 200 && $code < 300) {
            return self::item('Last delivery', 'ok', "{$what}, reached the panel.");
        }

        $why = match (true) {
            $code === 0 => "GitHub could not connect to {$expected}. The panel must be reachable from the internet over https.",
            $code === 401 => 'The panel rejected its signature: the webhook secret in the GitHub App does not match the panel\'s. Set the App up again in Settings → GitHub.',
            $code === 404 || $code === 405 => "Nothing answers at {$expected}. Check the panel's public URL in Settings → GitHub.",
            $code >= 500 => 'The panel answered with an error. Its log has the details.',
            default => "It was answered with HTTP {$code}.",
        };

        return self::item('Last delivery', 'failed', "{$what}, did not get through ({$last['status']}). {$why}");
    }

    private static function ago(string $time): string
    {
        try {
            return Carbon::parse($time)->diffForHumans();
        } catch (Throwable) {
            return 'recently';
        }
    }

    /**
     * @param  'ok'|'warning'|'failed'  $status
     * @return Item
     */
    private static function item(string $label, string $status, string $detail): array
    {
        return ['label' => $label, 'status' => $status, 'detail' => $detail];
    }

    /**
     * @param  list<Item>  $items
     * @return Result
     */
    private static function result(array $items): array
    {
        return [
            'passed' => ! in_array('failed', array_column($items, 'status'), true),
            'checked_at' => now()->toIso8601String(),
            'items' => $items,
        ];
    }
}

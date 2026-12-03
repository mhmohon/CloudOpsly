<?php

namespace App\Monitoring;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Alert;
use App\Models\Site;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks every live site for its home page, and checks when its certificate expires.
 */
class SiteMonitor
{
    public const FAILURES_BEFORE_ALERT = 2;

    public const TIMEOUT_SECONDS = 15;

    /** Hours between certificate checks: expiry dates change only on renewal. */
    public const SSL_CHECK_HOURS = 6;

    public function __construct(private Alerts $alerts, private CertificateReader $certificates) {}

    public function checkAll(): void
    {
        $sites = Site::query()->with('server')
            ->where('status', SiteStatus::Active)
            ->whereHas('server', fn ($query) => $query->where('status', ServerStatus::Active)
                ->whereIn('workspace_id', MonitorSettings::watchedWorkspaces()))
            ->get();

        foreach ($sites->chunk(20) as $chunk) {
            $this->checkUptime($chunk);
        }

        foreach ($sites as $site) {
            $this->checkCertificate($site);
        }
    }

    /**
     * @param  Collection<int, Site>  $sites
     */
    private function checkUptime(Collection $sites): void
    {
        $responses = Http::pool(fn (Pool $pool) => $sites->map(
            fn (Site $site) => $pool->as((string) $site->id)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withUserAgent(config('app.name').' uptime check')
                ->get($site->url()),
        )->all());

        foreach ($sites as $site) {
            $this->record($site, $responses[(string) $site->id] ?? null);
        }
    }

    private function record(Site $site, mixed $response): void
    {
        $error = match (true) {
            $response instanceof Response && $response->serverError() => "It answered with HTTP {$response->status()}.",
            $response instanceof Response => null,
            $response instanceof Throwable => self::describe($response),
            default => 'It did not answer.',
        };

        $milliseconds = $response instanceof Response && isset($response->handlerStats()['total_time'])
            ? (int) round($response->handlerStats()['total_time'] * 1000)
            : null;

        $site->forceFill([
            'uptime_status' => $error === null ? 'up' : 'down',
            'uptime_failures' => $error === null ? 0 : $site->uptime_failures + 1,
            'uptime_response_ms' => $milliseconds,
            'uptime_error' => $error,
            'uptime_checked_at' => now(),
        ])->save();

        $key = "site:{$site->id}:down";

        if ($error === null) {
            $this->alerts->resolve($key);
        } elseif ($site->uptime_failures >= self::FAILURES_BEFORE_ALERT) {
            $this->alerts->raise($key, 'site-down', Alert::CRITICAL, "{$site->domain} is down",
                "{$site->url()} failed {$site->uptime_failures} checks in a row. {$error}", site: $site);
        }
    }

    private static function describe(Throwable $e): string
    {
        $message = $e->getMessage();

        return match (true) {
            str_contains($message, 'timed out') => 'It did not answer within '.self::TIMEOUT_SECONDS.' seconds.',
            str_contains($message, 'resolve host') => 'Its domain does not resolve.',
            str_contains($message, 'SSL') || str_contains($message, 'certificate') => 'Its certificate is not valid: '.mb_strimwidth($message, 0, 160, '…'),
            str_contains($message, 'Connection refused') => 'The server refused the connection.',
            default => mb_strimwidth($message, 0, 200, '…'),
        };
    }

    private function checkCertificate(Site $site): void
    {
        $key = "site:{$site->id}:ssl";

        if ($site->ssl_status !== 'issued') {
            $this->alerts->resolve($key);

            return;
        }

        if ($site->ssl_checked_at !== null && $site->ssl_checked_at->gt(now()->subHours(self::SSL_CHECK_HOURS))) {
            return;
        }

        $expires = $this->certificates->expiresAt($site->domain);
        $site->forceFill(['ssl_expires_at' => $expires, 'ssl_checked_at' => now()])->save();

        if ($expires === null) {
            return;
        }

        $days = (int) floor(now()->diffInDays($expires, false));

        if ($days >= MonitorSettings::get('ssl_days', $site->server->workspace_id)) {
            $this->alerts->resolve($key);

            return;
        }

        $this->alerts->raise($key, 'ssl', $days <= 3 ? Alert::CRITICAL : Alert::WARNING,
            $days < 0 ? "The certificate for {$site->domain} has expired" : "The certificate for {$site->domain} expires soon",
            ($days < 0 ? 'It expired on ' : "It expires in {$days} days, on ").$expires->toFormattedDayDateString()
                .'. Certbot renews it by itself; if it has not, issue it again from the site page and check that the domain still points at the server.',
            site: $site);
    }
}

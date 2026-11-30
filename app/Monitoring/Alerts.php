<?php

namespace App\Monitoring;

use App\Models\Alert;
use App\Models\Server;
use App\Models\Site;

/**
 * Opens an alert when a problem is first seen and resolves it once it is gone.
 * People are told twice: when it starts and when it ends, never in between.
 */
class Alerts
{
    public function __construct(private AlertNotifier $notifier) {}

    public function raise(
        string $key,
        string $type,
        string $severity,
        string $title,
        string $message,
        ?Server $server = null,
        ?Site $site = null,
    ): Alert {
        $open = Alert::query()->open()->where('key', $key)->first();

        if ($open !== null) {
            // Still the same problem. The newest details are kept, without telling anyone again,
            // unless it got worse.
            $worse = $open->severity === Alert::WARNING && $severity === Alert::CRITICAL;
            $open->update(['severity' => $severity, 'title' => $title, 'message' => $message, 'last_seen_at' => now()]);

            if ($worse) {
                $this->notifier->opened($open);
            }

            return $open;
        }

        $alert = Alert::create([
            'key' => $key,
            'type' => $type,
            'severity' => $severity,
            'server_id' => $server->id ?? $site?->server_id,
            'site_id' => $site?->id,
            'title' => $title,
            'message' => $message,
            'opened_at' => now(),
            'last_seen_at' => now(),
        ]);

        $this->notifier->opened($alert);

        return $alert;
    }

    public function resolve(string $key): void
    {
        $this->resolveQuery(Alert::query()->open()->where('key', $key)->get());
    }

    /**
     * Resolve the open alerts whose key starts with $prefix, except those in $keep.
     *
     * @param  list<string>  $keep
     */
    public function resolvePrefix(string $prefix, array $keep = []): void
    {
        $this->resolveQuery(
            Alert::query()->open()->where('key', 'like', str_replace(['%', '_'], ['\%', '\_'], $prefix).'%')
                ->whereNotIn('key', $keep)->get(),
        );
    }

    /**
     * @param  iterable<Alert>  $alerts
     */
    private function resolveQuery(iterable $alerts): void
    {
        foreach ($alerts as $alert) {
            $alert->update(['resolved_at' => now()]);
            $this->notifier->resolved($alert);
        }
    }
}

<?php

namespace App\Monitoring;

use App\Models\Alert;
use App\Models\Setting;
use App\Notifications\DeploymentMessage;
use App\Notifications\DeploymentNotifier;
use App\Notifications\NotificationSettings;
use Carbon\CarbonInterface;

/**
 * Tells the team about an alert on the channels set under Settings → Notifications
 * (Slack, Discord, email). A failure to notify never stops the monitor.
 */
class AlertNotifier
{
    public function __construct(private DeploymentNotifier $sender) {}

    public function opened(Alert $alert): void
    {
        $this->send($alert, resolved: false);
    }

    public function resolved(Alert $alert): void
    {
        $this->send($alert, resolved: true);
    }

    /**
     * @return array<string, string> the channels that failed, with the reason
     */
    private function send(Alert $alert, bool $resolved): array
    {
        $workspaceId = $alert->workspaceId();

        if (! MonitorSettings::get('notify', $workspaceId)) {
            return [];
        }

        $settings = NotificationSettings::load($workspaceId);

        if (! $settings->hasChannels()) {
            return [];
        }

        return $this->sender->send(self::message($alert, $resolved), $settings);
    }

    public static function message(Alert $alert, bool $resolved): DeploymentMessage
    {
        $where = collect([$alert->server?->name, $alert->site?->domain])->filter()->implode(' / ');
        $title = ($resolved ? 'Resolved: ' : ($alert->severity === Alert::CRITICAL ? 'Critical: ' : 'Warning: '))
            .$alert->title.($where !== '' ? " ({$where})" : '');

        $body = $resolved
            ? 'This is no longer a problem. It lasted '.$alert->opened_at->diffForHumans($alert->resolved_at ?? now(), syntax: CarbonInterface::DIFF_ABSOLUTE).'.'
            : $alert->message;

        return new DeploymentMessage($title, $body, Setting::panelUrl().'/alerts', good: $resolved);
    }
}

<?php

namespace App\Notifications;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Setting;

/**
 * The words of a deploy notification, shared by Slack, Discord and email.
 */
final class DeploymentMessage
{
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
        public readonly bool $good,
    ) {}

    public static function for(Deployment $deployment): self
    {
        $site = $deployment->site;
        $commit = trim(($deployment->commit_sha !== null ? substr($deployment->commit_sha, 0, 7).' ' : '').($deployment->commit_message ?? ''));
        $rollback = $deployment->trigger === Deployment::TRIGGER_ROLLBACK;

        $title = match ($deployment->status) {
            DeploymentStatus::Succeeded => $rollback ? "Rolled back {$site->domain}" : "Deployed {$site->domain}",
            DeploymentStatus::Failed => $rollback ? "Rollback of {$site->domain} failed" : "Deploy of {$site->domain} failed",
            DeploymentStatus::Skipped => "Did not deploy {$site->domain}",
            default => "Deploying {$site->domain}",
        };

        $lines = array_filter([
            $commit !== '' ? $commit.($deployment->commit_author ? " ({$deployment->commit_author})" : '') : null,
            $deployment->note,
            match ($deployment->status) {
                DeploymentStatus::Failed => 'The live site was not changed.',
                default => null,
            },
            'Branch '.($site->branch ?? '?').' · '.self::trigger($deployment),
        ]);

        $url = $deployment->task_id !== null
            ? Setting::panelUrl().'/activity/'.$deployment->task_id
            : Setting::panelUrl().'/sites/'.$site->id;

        return new self($title, implode("\n", $lines), $url, $deployment->status === DeploymentStatus::Succeeded);
    }

    private static function trigger(Deployment $deployment): string
    {
        $by = $deployment->user?->name;

        return match ($deployment->trigger) {
            Deployment::TRIGGER_PUSH => 'pushed to GitHub',
            Deployment::TRIGGER_HOOK => 'deploy hook',
            Deployment::TRIGGER_ROLLBACK => 'rollback'.($by ? " by {$by}" : ''),
            Deployment::TRIGGER_CREATE => 'first deploy'.($by ? " by {$by}" : ''),
            default => 'Deploy button'.($by ? " by {$by}" : ''),
        };
    }
}

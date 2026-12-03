<?php

namespace App\Notifications;

use App\Enums\DeploymentStatus;
use App\Mail\DeploymentNotification;
use App\Models\Deployment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the team how a deploy ended, on Slack, Discord and by email.
 *
 * Failures are always sent. Successes only when the panel is set to send them.
 * One channel failing never stops the others.
 */
class DeploymentNotifier
{
    public function notify(Deployment $deployment): void
    {
        $settings = NotificationSettings::load($deployment->site->server->workspace_id);

        if (! $settings->hasChannels() || ! $this->wanted($deployment, $settings)) {
            return;
        }

        $this->send(DeploymentMessage::for($deployment), $settings);
    }

    /**
     * Send a message to every channel. Returns the channels that failed, with the reason.
     *
     * @return array<string, string>
     */
    public function send(DeploymentMessage $message, NotificationSettings $settings): array
    {
        $failures = [];

        if ($settings->slackUrl !== null) {
            $failures['Slack'] = $this->attempt(fn () => Http::timeout(10)->post($settings->slackUrl, [
                'text' => ($message->good ? ':white_check_mark: ' : ':x: ')."*{$message->title}*\n{$message->body}\n<{$message->url}|Open in the panel>",
            ])->throw());
        }

        if ($settings->discordUrl !== null) {
            $failures['Discord'] = $this->attempt(fn () => Http::timeout(10)->post($settings->discordUrl, [
                'embeds' => [[
                    'title' => $message->title,
                    'description' => $message->body,
                    'url' => $message->url,
                    'color' => $message->good ? 0x16A34A : 0xDC2626,
                ]],
            ])->throw());
        }

        if ($settings->emails !== []) {
            $failures['Email'] = $this->attempt(fn () => Mail::to($settings->emails)->send(new DeploymentNotification($message)));
        }

        return array_filter($failures, fn (?string $reason) => $reason !== null);
    }

    private function wanted(Deployment $deployment, NotificationSettings $settings): bool
    {
        return match ($deployment->status) {
            DeploymentStatus::Failed, DeploymentStatus::Skipped => true,
            DeploymentStatus::Succeeded => $settings->onSuccess,
            default => false,
        };
    }

    private function attempt(callable $send): ?string
    {
        try {
            $send();

            return null;
        } catch (Throwable $e) {
            Log::warning('A deploy notification could not be sent.', ['exception' => $e]);

            return $e->getMessage();
        }
    }
}

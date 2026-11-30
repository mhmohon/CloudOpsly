<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Notifications\DeploymentMessage;
use App\Notifications\DeploymentNotifier;
use App\Notifications\NotificationSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where the panel sends deploy results: Slack, Discord and email.
 */
class NotificationController extends Controller
{
    public function edit(): Response
    {
        $settings = NotificationSettings::load();

        return Inertia::render('settings/notifications', [
            // The webhook URLs are secrets: the page only learns whether one is set.
            'slack' => $settings->slackUrl !== null,
            'discord' => $settings->discordUrl !== null,
            'emails' => implode(', ', $settings->emails),
            'onSuccess' => $settings->onSuccess,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'slack_url' => ['nullable', 'url:https', 'starts_with:https://hooks.slack.com/', 'max:500'],
            'discord_url' => ['nullable', 'url:https', 'regex:#^https://(discord|discordapp)\.com/api/webhooks/#', 'max:500'],
            'clear_slack' => ['boolean'],
            'clear_discord' => ['boolean'],
            'emails' => ['nullable', 'string', 'max:1000'],
            'on_success' => ['boolean'],
        ], [
            'slack_url.starts_with' => 'Use a Slack incoming webhook URL, which starts with https://hooks.slack.com/.',
            'discord_url.regex' => 'Use a Discord webhook URL, which starts with https://discord.com/api/webhooks/.',
        ]);

        $emails = NotificationSettings::splitEmails((string) ($input['emails'] ?? ''));
        $invalid = array_filter($emails, fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) === false);

        if ($invalid !== []) {
            return back()->withErrors(['emails' => 'Not an email address: '.implode(', ', $invalid).'.']);
        }

        $current = NotificationSettings::load();

        // A blank URL field keeps the saved one, since the page never shows it.
        (new NotificationSettings(
            slackUrl: $request->boolean('clear_slack') ? null : ($input['slack_url'] ?? null ?: $current->slackUrl),
            discordUrl: $request->boolean('clear_discord') ? null : ($input['discord_url'] ?? null ?: $current->discordUrl),
            emails: $emails,
            onSuccess: $request->boolean('on_success'),
        ))->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Notification settings saved.']);

        return back();
    }

    public function test(DeploymentNotifier $notifier): RedirectResponse
    {
        $settings = NotificationSettings::load();

        if (! $settings->hasChannels()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Add Slack, Discord or an email address first.']);

            return back();
        }

        $failures = $notifier->send(new DeploymentMessage(
            title: 'Test message from '.config('app.name'),
            body: 'Deploy results will arrive here.',
            url: Setting::panelUrl().'/settings/notifications',
            good: true,
        ), $settings);

        Inertia::flash('toast', $failures === []
            ? ['type' => 'success', 'message' => 'Test message sent.']
            : ['type' => 'error', 'message' => 'Could not send to '.implode(', ', array_keys($failures)).': '.implode(' ', $failures)]);

        return back();
    }
}

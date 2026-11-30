import { Head, router, useForm } from '@inertiajs/react';
import { Send } from 'lucide-react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { edit, test, update } from '@/routes/notifications';

type Props = {
    slack: boolean;
    discord: boolean;
    emails: string;
    onSuccess: boolean;
};

export default function NotificationSettings({
    slack,
    discord,
    emails,
    onSuccess,
}: Readonly<Props>) {
    const form = useForm({
        slack_url: '',
        discord_url: '',
        clear_slack: false,
        clear_discord: false,
        emails,
        on_success: onSuccess,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(update().url, {
            preserveScroll: true,
            onSuccess: () =>
                form.setDefaults({
                    ...form.data,
                    slack_url: '',
                    discord_url: '',
                    clear_slack: false,
                    clear_discord: false,
                }),
            onFinish: () => form.reset('slack_url', 'discord_url'),
        });
    }

    return (
        <>
            <Head title="Notifications" />
            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Deploy notifications"
                    description="Where the panel reports a deploy that failed, or was not deployed because its checks failed. Successful deploys too, if you like. Monitoring alerts and failed backups are sent here as well."
                />

                <form onSubmit={submit} className="max-w-xl space-y-6">
                    <WebhookField
                        id="slack_url"
                        label="Slack"
                        saved={slack}
                        cleared={form.data.clear_slack}
                        value={form.data.slack_url}
                        placeholder="https://hooks.slack.com/services/…"
                        hint="An incoming webhook URL. In Slack: Apps → Incoming Webhooks → Add to a channel."
                        error={form.errors.slack_url}
                        onChange={(value) => form.setData('slack_url', value)}
                        onClear={(on) => form.setData('clear_slack', on)}
                    />

                    <WebhookField
                        id="discord_url"
                        label="Discord"
                        saved={discord}
                        cleared={form.data.clear_discord}
                        value={form.data.discord_url}
                        placeholder="https://discord.com/api/webhooks/…"
                        hint="In Discord: channel settings → Integrations → Webhooks → New Webhook → Copy Webhook URL."
                        error={form.errors.discord_url}
                        onChange={(value) => form.setData('discord_url', value)}
                        onClear={(on) => form.setData('clear_discord', on)}
                    />

                    <div className="grid gap-2">
                        <Label htmlFor="emails">Email</Label>
                        <Input
                            id="emails"
                            value={form.data.emails}
                            onChange={(e) =>
                                form.setData('emails', e.target.value)
                            }
                            placeholder="ops@example.com, you@example.com"
                            autoComplete="off"
                        />
                        <p className="text-sm text-muted-foreground">
                            Separate addresses with commas. Uses the
                            panel&apos;s mail settings.
                        </p>
                        <InputError message={form.errors.emails} />
                    </div>

                    <label className="flex items-center gap-3 text-sm">
                        <Checkbox
                            checked={form.data.on_success}
                            onCheckedChange={(on) =>
                                form.setData('on_success', on === true)
                            }
                        />
                        Also send a message when a deploy succeeds
                    </label>

                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            disabled={form.processing || !form.isDirty}
                        >
                            {form.processing && <Spinner />}
                            Save
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={
                                form.isDirty || !(slack || discord || emails)
                            }
                            onClick={() =>
                                router.post(
                                    test().url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <Send aria-hidden />
                            Send a test message
                        </Button>
                    </div>
                </form>
            </div>
        </>
    );
}

NotificationSettings.layout = {
    breadcrumbs: [{ title: 'Notifications', href: edit() }],
};

function WebhookField({
    id,
    label,
    saved,
    cleared,
    value,
    placeholder,
    hint,
    error,
    onChange,
    onClear,
}: Readonly<{
    id: string;
    label: string;
    saved: boolean;
    cleared: boolean;
    value: string;
    placeholder: string;
    hint: string;
    error?: string;
    onChange: (value: string) => void;
    onClear: (on: boolean) => void;
}>) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="url"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={
                    saved && !cleared
                        ? 'Saved. Paste a new URL to replace it.'
                        : placeholder
                }
                disabled={cleared}
                autoComplete="off"
                className="font-mono"
            />
            <p className="text-sm text-muted-foreground">{hint}</p>
            {saved && (
                <label className="flex items-center gap-2 text-sm text-muted-foreground">
                    <Checkbox
                        checked={cleared}
                        onCheckedChange={(on) => onClear(on === true)}
                    />
                    Stop sending to {label}
                </label>
            )}
            <InputError message={error} />
        </div>
    );
}

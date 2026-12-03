import { Head, router, useForm } from '@inertiajs/react';
import { Check, Hash, Mail, MessageSquare, Send } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Panel } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    FieldInline,
    FormFoot,
    Switch,
    saveStatus,
} from '@/layouts/settings/layout';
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

    const channels: [string, boolean, LucideIcon][] = [
        ['Slack', slack, Hash],
        ['Discord', discord, MessageSquare],
        ['Email', emails !== '', Mail],
    ];

    return (
        <>
            <Head title="Notifications" />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="Deploy notifications"
                    description="Where the panel reports a deploy that failed, or was not deployed because its checks failed. Successful deploys too, if you like. Monitoring alerts and failed backups are sent here as well."
                    className="xl:col-span-8"
                >
                    <form onSubmit={submit}>
                        <div className="grid gap-5">
                            <WebhookField
                                id="slack_url"
                                label="Slack"
                                saved={slack}
                                cleared={form.data.clear_slack}
                                value={form.data.slack_url}
                                placeholder="https://hooks.slack.com/services/…"
                                hint="An incoming webhook URL. In Slack: Apps → Incoming Webhooks → Add to a channel."
                                error={form.errors.slack_url}
                                onChange={(value) =>
                                    form.setData('slack_url', value)
                                }
                                onClear={(on) =>
                                    form.setData('clear_slack', on)
                                }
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
                                onChange={(value) =>
                                    form.setData('discord_url', value)
                                }
                                onClear={(on) =>
                                    form.setData('clear_discord', on)
                                }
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
                                <p className="text-[12.5px] text-muted-foreground">
                                    Separate addresses with commas. Uses the
                                    panel&apos;s mail settings.
                                </p>
                                <InputError message={form.errors.emails} />
                            </div>
                        </div>

                        <div className="mt-5 border-t pt-4">
                            <FieldInline
                                htmlFor="on_success"
                                icon={Check}
                                title="Also send a message when a deploy succeeds"
                                description="Failed deploys are always sent."
                            >
                                <Switch
                                    id="on_success"
                                    checked={form.data.on_success}
                                    onCheckedChange={(on) =>
                                        form.setData('on_success', on)
                                    }
                                />
                            </FieldInline>
                        </div>

                        <FormFoot
                            status={saveStatus({
                                dirty: form.isDirty,
                                processing: form.processing,
                                saved: form.recentlySuccessful,
                            })}
                        >
                            {form.isDirty && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        form.reset();
                                        form.clearErrors();
                                    }}
                                >
                                    Discard
                                </Button>
                            )}
                            <Button
                                type="submit"
                                disabled={form.processing || !form.isDirty}
                            >
                                {form.processing ? <Spinner /> : <Check />}
                                Save
                            </Button>
                        </FormFoot>
                    </form>
                </Panel>

                <Panel
                    title="Send a test"
                    description="A short message to every place set here"
                    className="xl:col-span-4"
                >
                    <ul className="row-list">
                        {channels.map(([name, on, Icon]) => (
                            <li key={name} className="min-h-0 py-2.5">
                                <span
                                    aria-hidden
                                    className="grid size-8 shrink-0 place-items-center rounded-[9px] bg-secondary text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]"
                                >
                                    <Icon className="size-4" />
                                </span>
                                <span className="flex-1 text-[13.5px] font-semibold">
                                    {name}
                                </span>
                                {on ? (
                                    <Tag tone="ok">Set</Tag>
                                ) : (
                                    <Tag tone="muted">Not set</Tag>
                                )}
                            </li>
                        ))}
                    </ul>
                    <Button
                        type="button"
                        variant="outline"
                        className="mt-4"
                        disabled={form.isDirty || !(slack || discord || emails)}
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
                    {form.isDirty && (
                        <p className="mt-2 text-[12.5px] text-muted-foreground">
                            Save your changes first.
                        </p>
                    )}
                </Panel>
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
            <div className="flex items-center gap-2">
                <Label htmlFor={id}>{label}</Label>
                {saved && !cleared && <Tag tone="ok">Saved</Tag>}
            </div>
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
            <p className="text-[12.5px] text-muted-foreground">{hint}</p>
            {saved && (
                <label className="flex w-fit items-center gap-2 text-[12.5px] font-medium text-secondary-foreground">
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

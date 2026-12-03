import { Head, Link, useForm } from '@inertiajs/react';
import {
    Archive,
    BellRing,
    Check,
    CirclePower,
    Globe,
    Radar,
    ServerCrash,
} from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Panel } from '@/components/kit/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    FieldInline,
    FormFoot,
    Switch,
    saveStatus,
} from '@/layouts/settings/layout';
import { edit, update } from '@/routes/monitoring';
import { edit as notificationSettings } from '@/routes/notifications';

type Props = {
    settings: {
        enabled: boolean;
        notify: boolean;
        disk: number;
        memory: number;
        cpu: number;
        ssl_days: number;
    };
    hasChannels: boolean;
};

const limits = [
    {
        key: 'disk',
        label: 'Disk full',
        suffix: '%',
        help: 'Any disk at or above this. Databases and deploys fail once a disk is full.',
    },
    {
        key: 'memory',
        label: 'Memory in use',
        suffix: '%',
        help: 'For 15 minutes in a row, so a short peak does not count.',
    },
    {
        key: 'cpu',
        label: 'CPU busy',
        suffix: '%',
        help: 'For 15 minutes in a row.',
    },
    {
        key: 'ssl_days',
        label: 'Certificate expires within',
        suffix: 'days',
        help: "Certbot renews certificates 30 days ahead, so an alert means renewal isn't working.",
    },
] as const;

const alwaysAlerts = [
    { icon: ServerCrash, text: "A server that can't be reached" },
    { icon: Globe, text: "A site that doesn't answer" },
    { icon: CirclePower, text: 'A stopped service' },
    { icon: Archive, text: 'A failed backup' },
];

export default function MonitoringSettings({
    settings,
    hasChannels,
}: Readonly<Props>) {
    const form = useForm(settings);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(update().url, { preserveScroll: true });
    }

    const linkClass =
        'rounded-sm font-semibold text-lime-text underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';

    return (
        <>
            <Head title="Monitoring" />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="Monitoring"
                    description="Every five minutes the panel reads each server and asks each site for its home page. These limits decide when it raises an alert."
                    className="xl:col-span-8"
                >
                    <form onSubmit={submit}>
                        <FieldInline
                            htmlFor="enabled"
                            icon={Radar}
                            title="Monitor servers and sites"
                            description="Needs the scheduler running (php artisan schedule:run every minute), like backups and deploys that wait for CI."
                        >
                            <Switch
                                id="enabled"
                                checked={form.data.enabled}
                                onCheckedChange={(checked) =>
                                    form.setData('enabled', checked)
                                }
                            />
                        </FieldInline>

                        <div className="mt-4 grid gap-x-4 gap-y-5 border-t pt-5 md:grid-cols-2">
                            {limits.map((limit) => (
                                <div
                                    key={limit.key}
                                    className="grid content-start gap-2"
                                >
                                    <Label htmlFor={limit.key}>
                                        {limit.label}
                                    </Label>
                                    <div className="relative w-36">
                                        <Input
                                            id={limit.key}
                                            type="number"
                                            inputMode="numeric"
                                            value={form.data[limit.key]}
                                            onChange={(e) =>
                                                form.setData(
                                                    limit.key,
                                                    Number(e.target.value),
                                                )
                                            }
                                            aria-describedby={`${limit.key}_help`}
                                            className="pr-12 tabular-nums"
                                        />
                                        <span
                                            aria-hidden
                                            className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-[12.5px] text-muted-foreground"
                                        >
                                            {limit.suffix}
                                        </span>
                                    </div>
                                    <p
                                        id={`${limit.key}_help`}
                                        className="text-[12.5px] text-muted-foreground"
                                    >
                                        <span className="sr-only">
                                            In {limit.suffix}.{' '}
                                        </span>
                                        {limit.help}
                                    </p>
                                    <InputError
                                        message={form.errors[limit.key]}
                                    />
                                </div>
                            ))}
                        </div>

                        <div className="mt-5 border-t pt-4">
                            <FieldInline
                                htmlFor="notify"
                                icon={BellRing}
                                title="Send alerts when they start and when they end"
                                description={
                                    <>
                                        To the same Slack, Discord and email
                                        addresses as deploy results.{' '}
                                        {hasChannels ? (
                                            <Link
                                                href={notificationSettings()}
                                                className={linkClass}
                                            >
                                                Change where
                                            </Link>
                                        ) : (
                                            <>
                                                None are set yet, so alerts only
                                                show in the panel.{' '}
                                                <Link
                                                    href={notificationSettings()}
                                                    className={linkClass}
                                                >
                                                    Add one
                                                </Link>
                                            </>
                                        )}
                                    </>
                                }
                            >
                                <Switch
                                    id="notify"
                                    checked={form.data.notify}
                                    onCheckedChange={(checked) =>
                                        form.setData('notify', checked)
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
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? <Spinner /> : <Check />}
                                Save
                            </Button>
                        </FormFoot>
                    </form>
                </Panel>

                <Panel
                    title="Always an alert"
                    description="These raise an alert whatever the limits say"
                    className="xl:col-span-4"
                >
                    <ul className="row-list">
                        {alwaysAlerts.map(({ icon: Icon, text }) => (
                            <li key={text} className="min-h-0 py-2.5">
                                <span
                                    aria-hidden
                                    className="grid size-8 shrink-0 place-items-center rounded-[9px] bg-secondary text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]"
                                >
                                    <Icon className="size-4" />
                                </span>
                                <span className="text-[13.5px] font-medium">
                                    {text}
                                </span>
                            </li>
                        ))}
                    </ul>
                </Panel>
            </div>
        </>
    );
}

MonitoringSettings.layout = {
    breadcrumbs: [{ title: 'Monitoring', href: edit() }],
};

import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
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

export default function MonitoringSettings({
    settings,
    hasChannels,
}: Readonly<Props>) {
    const form = useForm(settings);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(update().url, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Monitoring" />
            <form onSubmit={submit} className="space-y-8">
                <Heading
                    variant="small"
                    title="Monitoring"
                    description="Every five minutes the panel reads each server and asks each site for its home page. A server that can't be reached, a site that doesn't answer, a stopped service or a failed backup always raises an alert. These limits decide the rest."
                />

                <label className="flex items-start gap-3 text-sm">
                    <Checkbox
                        checked={form.data.enabled}
                        onCheckedChange={(checked) =>
                            form.setData('enabled', checked === true)
                        }
                        className="mt-0.5"
                    />
                    <span>
                        <span className="font-medium">
                            Monitor servers and sites
                        </span>
                        <span className="block text-muted-foreground">
                            Needs the scheduler running (php artisan
                            schedule:run every minute), like backups and deploys
                            that wait for CI.
                        </span>
                    </span>
                </label>

                <div className="grid gap-5 sm:grid-cols-2">
                    {limits.map((limit) => (
                        <div
                            key={limit.key}
                            className="grid content-start gap-2"
                        >
                            <Label htmlFor={limit.key}>{limit.label}</Label>
                            <div className="flex items-center gap-2">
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
                                    className="w-24"
                                />
                                <span className="text-sm text-muted-foreground">
                                    {limit.suffix}
                                </span>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {limit.help}
                            </p>
                            <InputError message={form.errors[limit.key]} />
                        </div>
                    ))}
                </div>

                <label className="flex items-start gap-3 text-sm">
                    <Checkbox
                        checked={form.data.notify}
                        onCheckedChange={(checked) =>
                            form.setData('notify', checked === true)
                        }
                        className="mt-0.5"
                    />
                    <span>
                        <span className="font-medium">
                            Send alerts when they start and when they end
                        </span>
                        <span className="block text-muted-foreground">
                            To the same Slack, Discord and email addresses as
                            deploy results.{' '}
                            {hasChannels ? (
                                <Link
                                    href={notificationSettings()}
                                    className="underline underline-offset-2"
                                >
                                    Change where
                                </Link>
                            ) : (
                                <>
                                    None are set yet, so alerts only show in the
                                    panel.{' '}
                                    <Link
                                        href={notificationSettings()}
                                        className="underline underline-offset-2"
                                    >
                                        Add one
                                    </Link>
                                </>
                            )}
                        </span>
                    </span>
                </label>

                <Button type="submit" disabled={form.processing}>
                    {form.processing && <Spinner />}
                    Save
                </Button>
            </form>
        </>
    );
}

MonitoringSettings.layout = {
    breadcrumbs: [{ title: 'Monitoring', href: edit() }],
};

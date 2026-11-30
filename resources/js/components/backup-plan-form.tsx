import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { index as storageSettings } from '@/routes/backup-storage';
import { store, update } from '@/routes/backups';

export type BackupFormOptions = {
    storages: { id: number; name: string }[];
    servers: {
        id: number;
        name: string;
        databases: { id: number; name: string; engine: string }[];
        sites: { id: number; domain: string }[];
    }[];
    timezone: string;
};

export type BackupPlanData = {
    id: number;
    name: string;
    server_id: number;
    backup_storage_id: number;
    databases: number[];
    sites: number[];
    frequency: 'hourly' | 'daily' | 'weekly';
    time: string;
    weekday: number | null;
    keep: number;
    enabled: boolean;
};

const WEEKDAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];

export function BackupPlanForm({
    plan,
    options,
    onSaved,
}: Readonly<{
    plan?: BackupPlanData;
    options: BackupFormOptions;
    onSaved?: () => void;
}>) {
    const form = useForm({
        name: plan?.name ?? '',
        server_id: plan?.server_id ?? options.servers[0]?.id ?? 0,
        backup_storage_id:
            plan?.backup_storage_id ?? options.storages[0]?.id ?? 0,
        databases: plan?.databases ?? ([] as number[]),
        sites: plan?.sites ?? ([] as number[]),
        frequency: plan?.frequency ?? 'daily',
        time: plan?.time ?? '02:00',
        weekday: plan?.weekday ?? 0,
        keep: plan?.keep ?? 7,
        enabled: plan?.enabled ?? true,
    });

    const server = options.servers.find((s) => s.id === form.data.server_id);

    if (options.storages.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">
                Add a bucket under{' '}
                <Link
                    href={storageSettings()}
                    className="underline underline-offset-2"
                >
                    Settings → Backup storage
                </Link>{' '}
                first.
            </p>
        );
    }

    function toggle(key: 'databases' | 'sites', id: number, on: boolean) {
        const current = form.data[key];
        form.setData(
            key,
            on ? [...current, id] : current.filter((value) => value !== id),
        );
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        const opts = { preserveScroll: true, onSuccess: () => onSaved?.() };

        if (plan) {
            form.put(update(plan.id).url, opts);
        } else {
            form.post(store().url, opts);
        }
    }

    return (
        <form onSubmit={submit} className="space-y-5">
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="plan_name">Name</Label>
                    <Input
                        id="plan_name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder="Nightly"
                    />
                    <InputError message={form.errors.name} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="plan_storage">Storage</Label>
                    <NativeSelect
                        id="plan_storage"
                        value={form.data.backup_storage_id}
                        onChange={(e) =>
                            form.setData(
                                'backup_storage_id',
                                Number(e.target.value),
                            )
                        }
                    >
                        {options.storages.map((storage) => (
                            <option key={storage.id} value={storage.id}>
                                {storage.name}
                            </option>
                        ))}
                    </NativeSelect>
                    <InputError message={form.errors.backup_storage_id} />
                </div>
                <div className="grid gap-2 sm:col-span-2">
                    <Label htmlFor="plan_server">Server</Label>
                    <NativeSelect
                        id="plan_server"
                        value={form.data.server_id}
                        onChange={(e) =>
                            form.setData({
                                ...form.data,
                                server_id: Number(e.target.value),
                                databases: [],
                                sites: [],
                            })
                        }
                    >
                        {options.servers.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}
                            </option>
                        ))}
                    </NativeSelect>
                    <InputError message={form.errors.server_id} />
                </div>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <div className="space-y-2">
                    <p className="text-sm font-medium">Databases</p>
                    {server?.databases.length ? (
                        server.databases.map((database) => (
                            <label
                                key={database.id}
                                className="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    checked={form.data.databases.includes(
                                        database.id,
                                    )}
                                    onCheckedChange={(checked) =>
                                        toggle(
                                            'databases',
                                            database.id,
                                            checked === true,
                                        )
                                    }
                                />
                                <span className="font-mono text-xs">
                                    {database.name}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {database.engine === 'mysql'
                                        ? 'MySQL'
                                        : 'PostgreSQL'}
                                </span>
                            </label>
                        ))
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            None on this server.
                        </p>
                    )}
                </div>
                <div className="space-y-2">
                    <p className="text-sm font-medium">Site files</p>
                    {server?.sites.length ? (
                        server.sites.map((site) => (
                            <label
                                key={site.id}
                                className="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    checked={form.data.sites.includes(site.id)}
                                    onCheckedChange={(checked) =>
                                        toggle(
                                            'sites',
                                            site.id,
                                            checked === true,
                                        )
                                    }
                                />
                                {site.domain}
                            </label>
                        ))
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            None on this server.
                        </p>
                    )}
                    <p className="text-xs text-muted-foreground">
                        Sites deployed from Git keep only their shared folder
                        (.env, storage, uploads). Others keep everything.
                    </p>
                </div>
                <div className="sm:col-span-2">
                    <InputError message={form.errors.databases} />
                </div>
            </div>

            <div className="grid gap-4 sm:grid-cols-4">
                <div className="grid gap-2">
                    <Label htmlFor="plan_frequency">How often</Label>
                    <NativeSelect
                        id="plan_frequency"
                        value={form.data.frequency}
                        onChange={(e) =>
                            form.setData(
                                'frequency',
                                e.target.value as BackupPlanData['frequency'],
                            )
                        }
                    >
                        <option value="hourly">Every hour</option>
                        <option value="daily">Every day</option>
                        <option value="weekly">Every week</option>
                    </NativeSelect>
                </div>
                {form.data.frequency === 'weekly' && (
                    <div className="grid gap-2">
                        <Label htmlFor="plan_weekday">On</Label>
                        <NativeSelect
                            id="plan_weekday"
                            value={form.data.weekday}
                            onChange={(e) =>
                                form.setData('weekday', Number(e.target.value))
                            }
                        >
                            {WEEKDAYS.map((day, i) => (
                                <option key={day} value={i}>
                                    {day}
                                </option>
                            ))}
                        </NativeSelect>
                    </div>
                )}
                <div className="grid gap-2">
                    <Label htmlFor="plan_time">
                        {form.data.frequency === 'hourly'
                            ? 'Minute past the hour'
                            : `At (${options.timezone})`}
                    </Label>
                    <Input
                        id="plan_time"
                        type="time"
                        value={form.data.time}
                        onChange={(e) => form.setData('time', e.target.value)}
                    />
                    <InputError message={form.errors.time} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="plan_keep">Backups to keep</Label>
                    <Input
                        id="plan_keep"
                        type="number"
                        min={1}
                        max={365}
                        value={form.data.keep}
                        onChange={(e) =>
                            form.setData('keep', Number(e.target.value))
                        }
                    />
                    <InputError message={form.errors.keep} />
                </div>
            </div>

            <label className="flex items-center gap-2 text-sm">
                <Checkbox
                    checked={form.data.enabled}
                    onCheckedChange={(checked) =>
                        form.setData('enabled', checked === true)
                    }
                />
                Run on schedule (when off, backups only run with Back up now)
            </label>

            <Button type="submit" disabled={form.processing}>
                {form.processing && <Spinner />}
                {plan ? 'Save plan' : 'Create plan'}
            </Button>
        </form>
    );
}

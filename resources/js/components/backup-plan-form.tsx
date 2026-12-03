import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Segmented } from '@/components/kit/segmented';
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
                    className="font-semibold text-lime-text hover:underline"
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
        <form onSubmit={submit} className="space-y-6">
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
                <fieldset className="space-y-2">
                    <legend className="mb-2 text-[12.5px] font-semibold text-secondary-foreground">
                        Databases
                    </legend>
                    <div className="space-y-0.5 rounded-[14px] bg-secondary p-2 shadow-[inset_0_0_0_1px_var(--border)]">
                        {server?.databases.length ? (
                            server.databases.map((database) => (
                                <label
                                    key={database.id}
                                    className="flex min-h-9 cursor-pointer items-center gap-2.5 rounded-[9px] px-2 text-sm hover:bg-wash"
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
                            <p className="px-2 py-2 text-sm text-muted-foreground">
                                None on this server.
                            </p>
                        )}
                    </div>
                </fieldset>
                <fieldset className="space-y-2">
                    <legend className="mb-2 text-[12.5px] font-semibold text-secondary-foreground">
                        Site files
                    </legend>
                    <div className="space-y-0.5 rounded-[14px] bg-secondary p-2 shadow-[inset_0_0_0_1px_var(--border)]">
                        {server?.sites.length ? (
                            server.sites.map((site) => (
                                <label
                                    key={site.id}
                                    className="flex min-h-9 cursor-pointer items-center gap-2.5 rounded-[9px] px-2 text-sm hover:bg-wash"
                                >
                                    <Checkbox
                                        checked={form.data.sites.includes(
                                            site.id,
                                        )}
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
                            <p className="px-2 py-2 text-sm text-muted-foreground">
                                None on this server.
                            </p>
                        )}
                    </div>
                    <p className="text-[12.5px] text-muted-foreground">
                        Sites deployed from Git keep only their shared folder
                        (.env, storage, uploads). Others keep everything.
                    </p>
                </fieldset>
                <div className="sm:col-span-2">
                    <InputError message={form.errors.databases} />
                </div>
            </div>

            <div className="grid gap-2">
                <p className="text-[12.5px] leading-none font-semibold text-secondary-foreground">
                    How often
                </p>
                <Segmented
                    label="How often"
                    value={form.data.frequency}
                    onChange={(value) => form.setData('frequency', value)}
                    options={[
                        ['hourly', 'Every hour'],
                        ['daily', 'Every day'],
                        ['weekly', 'Every week'],
                    ]}
                    className="self-start"
                />
                <InputError message={form.errors.frequency} />
            </div>

            <div className="grid gap-4 sm:grid-cols-3">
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

            <label className="flex min-h-10 cursor-pointer items-center gap-2.5 rounded-[14px] bg-secondary px-3.5 py-2.5 text-sm shadow-[inset_0_0_0_1px_var(--border)]">
                <Checkbox
                    checked={form.data.enabled}
                    onCheckedChange={(checked) =>
                        form.setData('enabled', checked === true)
                    }
                />
                Run on schedule (when off, backups only run with Back up now)
            </label>

            <div className="-mx-5 -mb-5 flex flex-wrap items-center justify-between gap-3 border-t px-5 py-3">
                <p className="text-[12.5px] text-muted-foreground">
                    {form.isDirty
                        ? 'Unsaved changes'
                        : plan
                          ? 'Everything is saved'
                          : 'Nothing is backed up until you create the plan'}
                </p>
                <div className="flex items-center gap-2">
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
                        {form.processing && <Spinner />}
                        {plan ? 'Save plan' : 'Create plan'}
                    </Button>
                </div>
            </div>
        </form>
    );
}

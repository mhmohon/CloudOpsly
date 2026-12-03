import { Head, router, useForm } from '@inertiajs/react';
import { Archive, Pencil, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { destroy, index, store, update } from '@/routes/backup-storage';

type Storage = {
    id: number;
    name: string;
    endpoint: string;
    region: string;
    bucket: string;
    path_prefix: string | null;
    path_style: boolean;
    access_key_hint: string;
    plans_count: number;
};

const presets = [
    {
        label: 'AWS S3',
        endpoint: 'https://s3.us-east-1.amazonaws.com',
        region: 'us-east-1',
        path_style: false,
    },
    {
        label: 'Cloudflare R2',
        endpoint: 'https://ACCOUNT_ID.r2.cloudflarestorage.com',
        region: 'auto',
        path_style: true,
    },
    {
        label: 'Backblaze B2',
        endpoint: 'https://s3.us-west-004.backblazeb2.com',
        region: 'us-west-004',
        path_style: true,
    },
    {
        label: 'DigitalOcean Spaces',
        endpoint: 'https://nyc3.digitaloceanspaces.com',
        region: 'nyc3',
        path_style: false,
    },
];

export default function BackupStorageSettings({
    storages,
}: Readonly<{ storages: Storage[] }>) {
    const [editing, setEditing] = useState<Storage | null>(null);

    function remove(storage: Storage) {
        if (
            confirm(
                `Remove "${storage.name}" from the panel? The backups already in the bucket stay there.`,
            )
        ) {
            router.delete(destroy(storage.id).url, { preserveScroll: true });
        }
    }

    return (
        <>
            <Head title="Backup storage" />
            <div className="space-y-10">
                <section className="space-y-4">
                    <Heading
                        variant="small"
                        title="Backup storage"
                        description="S3-compatible buckets that backups are uploaded to. The keys stay in the panel: servers upload through links that allow one file each and expire after a few hours."
                    />

                    {storages.length === 0 ? (
                        <p className="rounded-xl border border-dashed p-5 text-sm text-muted-foreground">
                            No storage yet. Add a bucket below, then create a
                            backup plan under Backups.
                        </p>
                    ) : (
                        <ul className="divide-y rounded-xl border bg-card shadow-card">
                            {storages.map((storage) => (
                                <li
                                    key={storage.id}
                                    className="flex items-center gap-3 p-4"
                                >
                                    <Archive
                                        className="size-4 shrink-0 text-muted-foreground"
                                        aria-hidden
                                    />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">
                                            {storage.name}
                                        </p>
                                        <p className="truncate font-mono text-xs text-muted-foreground">
                                            {storage.bucket}
                                            {storage.path_prefix &&
                                                `/${storage.path_prefix}`}{' '}
                                            · {storage.endpoint}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            Key {storage.access_key_hint} ·{' '}
                                            {storage.plans_count}{' '}
                                            {storage.plans_count === 1
                                                ? 'plan'
                                                : 'plans'}
                                        </p>
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        onClick={() => setEditing(storage)}
                                        aria-label={`Edit ${storage.name}`}
                                    >
                                        <Pencil aria-hidden />
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="text-destructive"
                                        onClick={() => remove(storage)}
                                        disabled={storage.plans_count > 0}
                                        title={
                                            storage.plans_count > 0
                                                ? 'Backup plans use this storage'
                                                : undefined
                                        }
                                        aria-label={`Remove ${storage.name}`}
                                    >
                                        <Trash2 aria-hidden />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <StorageForm
                    key={editing?.id ?? 'new'}
                    storage={editing}
                    onDone={() => setEditing(null)}
                />
            </div>
        </>
    );
}

function StorageForm({
    storage,
    onDone,
}: Readonly<{ storage: Storage | null; onDone: () => void }>) {
    const form = useForm({
        name: storage?.name ?? '',
        endpoint: storage?.endpoint ?? '',
        region: storage?.region ?? '',
        bucket: storage?.bucket ?? '',
        path_prefix: storage?.path_prefix ?? '',
        access_key: '',
        secret_key: '',
        path_style: storage?.path_style ?? true,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onDone();
            },
        };

        if (storage) {
            form.put(update(storage.id).url, options);
        } else {
            form.post(store().url, options);
        }
    }

    const field = (
        key: 'name' | 'endpoint' | 'region' | 'bucket' | 'path_prefix',
        label: string,
        placeholder?: string,
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={key}>{label}</Label>
            <Input
                id={key}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                placeholder={placeholder}
                autoComplete="off"
            />
            <InputError message={form.errors[key]} />
        </div>
    );

    return (
        <section className="space-y-4">
            <Heading
                variant="small"
                title={storage ? `Edit ${storage.name}` : 'Add storage'}
                description="The panel writes, reads back and deletes a small test file before saving, so a typo shows up now rather than at the first backup."
            />

            {!storage && (
                <div className="flex flex-wrap gap-2">
                    {presets.map((preset) => (
                        <Button
                            key={preset.label}
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData({
                                    ...form.data,
                                    name: form.data.name || preset.label,
                                    endpoint: preset.endpoint,
                                    region: preset.region,
                                    path_style: preset.path_style,
                                })
                            }
                        >
                            {preset.label}
                        </Button>
                    ))}
                </div>
            )}

            <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                {field('name', 'Name', 'Offsite backups')}
                {field('bucket', 'Bucket', 'my-backups')}
                <div className="sm:col-span-2">
                    {field(
                        'endpoint',
                        'Endpoint',
                        'https://s3.us-east-1.amazonaws.com',
                    )}
                </div>
                {field('region', 'Region', 'us-east-1 or auto')}
                {field(
                    'path_prefix',
                    'Folder in the bucket (optional)',
                    'panel',
                )}
                <div className="grid gap-2">
                    <Label htmlFor="access_key">Access key ID</Label>
                    <Input
                        id="access_key"
                        value={form.data.access_key}
                        onChange={(e) =>
                            form.setData('access_key', e.target.value)
                        }
                        placeholder={
                            storage ? 'Leave blank to keep' : undefined
                        }
                        autoComplete="off"
                    />
                    <InputError message={form.errors.access_key} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="secret_key">Secret access key</Label>
                    <Input
                        id="secret_key"
                        type="password"
                        value={form.data.secret_key}
                        onChange={(e) =>
                            form.setData('secret_key', e.target.value)
                        }
                        placeholder={
                            storage ? 'Leave blank to keep' : undefined
                        }
                        autoComplete="new-password"
                    />
                    <InputError message={form.errors.secret_key} />
                </div>
                <label className="flex items-start gap-3 text-sm sm:col-span-2">
                    <Checkbox
                        checked={form.data.path_style}
                        onCheckedChange={(checked) =>
                            form.setData('path_style', checked === true)
                        }
                        className="mt-0.5"
                    />
                    <span>
                        <span className="font-medium">
                            Bucket name in the path
                        </span>
                        <span className="block text-muted-foreground">
                            endpoint/bucket/file. Needed by R2, B2 and MinIO.
                            Turn off for AWS and Spaces, which use
                            bucket.endpoint/file.
                        </span>
                    </span>
                </label>
                <p className="text-xs text-muted-foreground sm:col-span-2">
                    The key needs permission to read, write and delete objects
                    in this bucket. A single file can be up to 5 GB.
                </p>
                <div className="flex gap-2 sm:col-span-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {storage ? 'Test and save' : 'Test and add'}
                    </Button>
                    {storage && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onDone}
                        >
                            Cancel
                        </Button>
                    )}
                </div>
            </form>
        </section>
    );
}

BackupStorageSettings.layout = {
    breadcrumbs: [{ title: 'Backup storage', href: index() }],
};

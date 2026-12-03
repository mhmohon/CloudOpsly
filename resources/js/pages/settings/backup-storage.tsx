import { Head, router, useForm } from '@inertiajs/react';
import { Archive, Check, FolderTree, Pencil, Plus, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { EmptyState } from '@/components/kit/empty-state';
import { Monogram } from '@/components/kit/monogram';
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
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="Backup storage"
                    description="S3-compatible buckets that backups are uploaded to. The keys stay in the panel: servers upload through links that allow one file each and expire after a few hours."
                    flush
                    className="xl:col-span-12"
                >
                    {storages.length === 0 ? (
                        <div className="border-t">
                            <EmptyState
                                icon={Archive}
                                title="No storage yet"
                                className="border-0 bg-transparent py-10 shadow-none"
                            >
                                Add a bucket below, then create a backup plan
                                under Backups.
                            </EmptyState>
                        </div>
                    ) : (
                        <ul className="row-list border-t px-5">
                            {storages.map((storage) => (
                                <li key={storage.id}>
                                    <Monogram
                                        name={storage.name}
                                        icon={Archive}
                                    />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-[13.5px] font-semibold">
                                            {storage.name}
                                        </p>
                                        <p className="truncate font-mono text-[12px] text-muted-foreground">
                                            {storage.bucket}
                                            {storage.path_prefix &&
                                                `/${storage.path_prefix}`}{' '}
                                            · {storage.endpoint}
                                        </p>
                                        <p className="text-[12px] text-muted-foreground sm:hidden">
                                            Key {storage.access_key_hint} ·{' '}
                                            {storage.plans_count}{' '}
                                            {storage.plans_count === 1
                                                ? 'plan'
                                                : 'plans'}
                                        </p>
                                    </div>
                                    <div className="hidden shrink-0 text-right text-[12.5px] text-muted-foreground sm:block">
                                        <p>Key {storage.access_key_hint}</p>
                                        <p>
                                            {storage.plans_count}{' '}
                                            {storage.plans_count === 1
                                                ? 'plan'
                                                : 'plans'}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-1">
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
                                            className="text-muted-foreground hover:bg-err-tint hover:text-err"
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
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>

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
        <div className="grid content-start gap-2">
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
        <>
            <Panel
                title={storage ? `Edit ${storage.name}` : 'Add storage'}
                description="The panel writes, reads back and deletes a small test file before saving, so a typo shows up now rather than at the first backup."
                className={storage ? 'xl:col-span-12' : 'xl:col-span-8'}
            >
                <form onSubmit={submit}>
                    <div className="grid gap-4 md:grid-cols-2">
                        {field('name', 'Name', 'Offsite backups')}
                        {field('bucket', 'Bucket', 'my-backups')}
                        <div className="md:col-span-2">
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
                        <div className="grid content-start gap-2">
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
                        <div className="grid content-start gap-2">
                            <Label htmlFor="secret_key">
                                Secret access key
                            </Label>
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
                    </div>

                    <div className="mt-5 border-t pt-4">
                        <FieldInline
                            htmlFor="path_style"
                            icon={FolderTree}
                            title="Bucket name in the path"
                            description="endpoint/bucket/file. Needed by R2, B2 and MinIO. Turn off for AWS and Spaces, which use bucket.endpoint/file."
                        >
                            <Switch
                                id="path_style"
                                checked={form.data.path_style}
                                onCheckedChange={(checked) =>
                                    form.setData('path_style', checked)
                                }
                            />
                        </FieldInline>
                    </div>

                    <p className="mt-4 text-[12.5px] text-muted-foreground">
                        The key needs permission to read, write and delete
                        objects in this bucket. A single file can be up to 5 GB.
                    </p>

                    <FormFoot
                        status={saveStatus({
                            dirty: form.isDirty,
                            processing: form.processing,
                            idle: storage
                                ? 'No changes yet'
                                : 'Nothing added yet',
                        })}
                    >
                        {storage ? (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={onDone}
                            >
                                Cancel
                            </Button>
                        ) : (
                            form.isDirty && (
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
                            )
                        )}
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? (
                                <Spinner />
                            ) : storage ? (
                                <Check />
                            ) : (
                                <Plus />
                            )}
                            {storage ? 'Test and save' : 'Test and add'}
                        </Button>
                    </FormFoot>
                </form>
            </Panel>

            {!storage && (
                <Panel
                    title="Start from a provider"
                    description="Fills in the endpoint, region and path style for you"
                    className="xl:col-span-4"
                >
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-1">
                        {presets.map((preset) => (
                            <Button
                                key={preset.label}
                                type="button"
                                variant="outline"
                                className="justify-start"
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
                                <Monogram
                                    name={preset.label}
                                    size="sm"
                                    className="-ml-1"
                                />
                                {preset.label}
                            </Button>
                        ))}
                    </div>
                </Panel>
            )}
        </>
    );
}

BackupStorageSettings.layout = {
    breadcrumbs: [{ title: 'Backup storage', href: index() }],
};

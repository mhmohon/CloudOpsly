import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    Database,
    Download,
    FolderArchive,
    Pencil,
    Play,
    RotateCcw,
    Trash2,
} from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useState } from 'react';
import {
    BackupPlanForm,
    type BackupFormOptions,
} from '@/components/backup-plan-form';
import { BackupStatusBadge } from '@/components/backup-status-badge';
import InputError from '@/components/input-error';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { useMagnetic } from '@/hooks/use-magnetic';
import { duration, timeAgo } from '@/lib/format';
import { formatBytes } from '@/lib/json';
import { destroy, index, run } from '@/routes/backups';
import { download, restore } from '@/routes/backups/files';
import { destroy as destroyRun } from '@/routes/backups/runs';
import { show as showServer } from '@/routes/servers';
import { show as showTask } from '@/routes/tasks';
import type { BackupRun } from '@/types';
import type { PlanSummary } from './index';

type Props = BackupFormOptions & {
    plan: PlanSummary;
    backups: BackupRun[];
};

export default function BackupPlanPage({
    plan,
    backups,
    ...options
}: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const cta = useMagnetic<HTMLButtonElement>();
    const [editing, setEditing] = useState(false);
    const [starting, setStarting] = useState(false);
    const running = backups.some((b) => b.status === 'running');
    const { start, stop } = usePoll(
        4000,
        { only: ['backups', 'plan'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (running) {
            start();
        } else {
            stop();
        }
    }, [running, start, stop]);

    function backUpNow() {
        setStarting(true);
        router.post(
            run(plan.id).url,
            {},
            {
                preserveScroll: true,
                onFinish: () => setStarting(false),
            },
        );
    }

    const latest = backups[0] ?? null;
    const kept = backups.filter((b) => b.status === 'succeeded');
    const stored = kept.reduce((n, b) => n + (b.size_bytes ?? 0), 0);

    return (
        <>
            <Head title={plan.name} />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title={plan.name}
                    eyebrow={
                        plan.enabled ? (
                            <Tag tone="ok">On schedule</Tag>
                        ) : (
                            <Tag tone="muted">Paused</Tag>
                        )
                    }
                    description={
                        <span className="flex flex-wrap gap-x-4 gap-y-1">
                            {plan.server && (
                                <Link
                                    href={showServer(plan.server.id)}
                                    className="font-semibold text-lime-text hover:underline"
                                >
                                    {plan.server.name}
                                </Link>
                            )}
                            <span>to {plan.storage?.name}</span>
                        </span>
                    }
                    actions={
                        isAdmin && (
                            <>
                                <DeletePlan
                                    name={plan.name}
                                    id={plan.id}
                                    count={backups.length}
                                />
                                <Button
                                    variant="outline"
                                    onClick={() => setEditing(!editing)}
                                    aria-expanded={editing}
                                >
                                    <Pencil aria-hidden />
                                    Edit
                                </Button>
                                <Button
                                    ref={cta}
                                    onClick={backUpNow}
                                    disabled={running || starting}
                                >
                                    {starting || running ? (
                                        <Spinner />
                                    ) : (
                                        <Play aria-hidden />
                                    )}
                                    {running ? 'Backing up' : 'Back up now'}
                                </Button>
                            </>
                        )
                    }
                />

                <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Fact label="Schedule">
                        {plan.enabled ? plan.schedule : 'Paused'}
                    </Fact>
                    <Fact label="Next run">
                        {plan.enabled && plan.next_run_at
                            ? timeAgo(plan.next_run_at)
                            : '—'}
                    </Fact>
                    <Fact label="Keeps">
                        {plan.keep}{' '}
                        <span className="text-[13px] font-normal text-muted-foreground">
                            {plan.keep === 1 ? 'backup' : 'backups'}
                        </span>
                    </Fact>
                    <Fact label="Last backup">
                        {latest ? (
                            <span className="flex items-center gap-2">
                                {timeAgo(latest.created_at)}
                                <BackupStatusBadge status={latest.status} />
                            </span>
                        ) : (
                            '—'
                        )}
                    </Fact>
                </dl>

                {editing && (
                    <Panel
                        title="Edit plan"
                        description="Changes apply from the next run."
                    >
                        <BackupPlanForm
                            plan={plan}
                            options={options}
                            onSaved={() => setEditing(false)}
                        />
                    </Panel>
                )}

                <Panel
                    flush
                    title="Backups"
                    description={
                        backups.length === 0
                            ? 'None yet'
                            : `${backups.length} ${backups.length === 1 ? 'backup' : 'backups'}${stored > 0 ? ` · ${formatBytes(stored)} kept` : ''}`
                    }
                >
                    {backups.length === 0 ? (
                        <p className="border-t px-5 py-10 text-center text-sm text-muted-foreground">
                            No backups yet.{' '}
                            {plan.enabled && plan.next_run_at
                                ? `The first runs ${timeAgo(plan.next_run_at)}.`
                                : ''}
                        </p>
                    ) : (
                        <div className="data-table-wrap">
                            <table className="data-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Backup</th>
                                        <th scope="col">Status</th>
                                        <th scope="col">Took</th>
                                        <th scope="col" className="num">
                                            Size
                                        </th>
                                        <th scope="col">
                                            <span className="sr-only">
                                                Actions
                                            </span>
                                        </th>
                                    </tr>
                                </thead>
                                {backups.map((backup) => (
                                    <BackupRow
                                        key={backup.id}
                                        backup={backup}
                                        isAdmin={isAdmin}
                                    />
                                ))}
                            </table>
                        </div>
                    )}
                    <PanelFoot>
                        Only the newest {plan.keep} successful backups are kept;
                        older ones are removed from storage after each new one
                        works.
                    </PanelFoot>
                </Panel>
            </div>
        </>
    );
}

/** A key figure in a sunken tile. */
function Fact({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="min-w-0 rounded-[14px] bg-secondary p-3.5 shadow-[inset_0_0_0_1px_var(--border)]">
            <dt className="text-[12px] text-muted-foreground">{label}</dt>
            <dd className="mt-1 truncate text-[17px] font-semibold tracking-[-0.01em]">
                {children}
            </dd>
        </div>
    );
}

function BackupRow({
    backup,
    isAdmin,
}: Readonly<{ backup: BackupRun; isAdmin: boolean }>) {
    function remove() {
        if (
            confirm(
                'Remove this backup from storage? It cannot be brought back.',
            )
        ) {
            router.delete(destroyRun(backup.id).url, { preserveScroll: true });
        }
    }

    return (
        <tbody>
            <tr>
                <td className="whitespace-nowrap">
                    <span className="grid leading-[1.3]">
                        <b className="font-semibold">
                            {backup.created_at &&
                                new Date(backup.created_at).toLocaleString()}
                        </b>
                        {backup.user && (
                            <small className="text-[12px] text-muted-foreground">
                                started by {backup.user}
                            </small>
                        )}
                    </span>
                </td>
                <td>
                    <BackupStatusBadge status={backup.status} />
                </td>
                <td className="whitespace-nowrap text-muted-foreground">
                    {backup.status === 'running'
                        ? `running for ${duration(backup.created_at, null)}`
                        : `took ${duration(backup.created_at, backup.finished_at)}`}
                </td>
                <td className="num whitespace-nowrap text-muted-foreground">
                    {backup.size_bytes !== null
                        ? formatBytes(backup.size_bytes)
                        : '—'}
                </td>
                <td>
                    <div className="flex items-center justify-end gap-1">
                        {backup.task_id && (
                            <Button variant="ghost" size="sm" asChild>
                                <Link href={showTask(backup.task_id)}>
                                    Output
                                </Link>
                            </Button>
                        )}
                        {isAdmin && backup.status !== 'running' && (
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                className="text-destructive"
                                onClick={remove}
                                aria-label="Remove this backup"
                            >
                                <Trash2 aria-hidden />
                            </Button>
                        )}
                    </div>
                </td>
            </tr>
            {(backup.error || backup.files.length > 0) && (
                <tr className="hover:bg-transparent!">
                    <td colSpan={5} className="h-auto! border-t-0! pt-0!">
                        {backup.error && (
                            <p className="mb-2 rounded-[11px] bg-err-tint px-3 py-2 text-sm text-err">
                                {backup.error}
                            </p>
                        )}
                        <ul className="space-y-1.5">
                            {backup.files.map((file, i) => {
                                const Icon =
                                    file.type === 'database'
                                        ? Database
                                        : FolderArchive;

                                return (
                                    <li
                                        key={`${file.type}-${file.name}`}
                                        className="flex flex-wrap items-center justify-between gap-2 rounded-[11px] bg-secondary px-3 py-1.5 text-sm shadow-[inset_0_0_0_1px_var(--border)]"
                                    >
                                        <span className="flex min-w-0 items-center gap-2.5">
                                            <Monogram
                                                name={file.name}
                                                icon={Icon}
                                                size="sm"
                                            />
                                            <span className="truncate">
                                                {file.type === 'database'
                                                    ? `Database ${file.name}`
                                                    : `Files of ${file.name}`}
                                            </span>
                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                {formatBytes(file.size)}
                                            </span>
                                        </span>
                                        {isAdmin &&
                                            backup.status === 'succeeded' && (
                                                <span className="flex gap-1">
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        asChild
                                                    >
                                                        <a
                                                            href={
                                                                download([
                                                                    backup.id,
                                                                    i,
                                                                ]).url
                                                            }
                                                        >
                                                            <Download
                                                                aria-hidden
                                                            />
                                                            Download
                                                        </a>
                                                    </Button>
                                                    <RestoreFile
                                                        backupId={backup.id}
                                                        index={i}
                                                        file={file}
                                                        when={backup.created_at}
                                                    />
                                                </span>
                                            )}
                                    </li>
                                );
                            })}
                        </ul>
                    </td>
                </tr>
            )}
        </tbody>
    );
}

function RestoreFile({
    backupId,
    index: fileIndex,
    file,
    when,
}: Readonly<{
    backupId: number;
    index: number;
    file: BackupRun['files'][number];
    when: string | null;
}>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm_name: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(restore([backupId, fileIndex]).url, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogTrigger asChild>
                <Button variant="ghost" size="sm">
                    <RotateCcw aria-hidden />
                    Restore
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>
                            Restore{' '}
                            {file.type === 'database' ? 'database' : 'files of'}{' '}
                            {file.name}?
                        </DialogTitle>
                        <DialogDescription>
                            {file.type === 'database'
                                ? `Every table in the backup is replaced with its copy from ${when ? new Date(when).toLocaleString() : 'then'}. Changes made since are lost. Tables that are not in the backup are left alone.`
                                : `Files in the backup replace the site's files of the same name, as they were on ${when ? new Date(when).toLocaleString() : 'then'}. Files that are not in the backup are left alone.`}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`restore_${backupId}_${fileIndex}`}>
                            Type <span className="font-mono">{file.name}</span>{' '}
                            to confirm
                        </Label>
                        <Input
                            id={`restore_${backupId}_${fileIndex}`}
                            value={form.data.confirm_name}
                            onChange={(e) =>
                                form.setData('confirm_name', e.target.value)
                            }
                            autoComplete="off"
                        />
                        <InputError message={form.errors.confirm_name} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={
                                form.processing ||
                                form.data.confirm_name !== file.name
                            }
                        >
                            {form.processing && <Spinner />}
                            Restore
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function DeletePlan({
    id,
    name,
    count,
}: Readonly<{ id: number; name: string; count: number }>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm_name: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.delete(destroy(id).url, { onSuccess: () => setOpen(false) });
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Trash2 aria-hidden />
                    Delete
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>Delete {name}?</DialogTitle>
                        <DialogDescription>
                            The plan stops, and its {count}{' '}
                            {count === 1 ? 'backup is' : 'backups are'} removed
                            from storage for good.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="delete_plan_name">
                            Type <span className="font-mono">{name}</span> to
                            confirm
                        </Label>
                        <Input
                            id="delete_plan_name"
                            value={form.data.confirm_name}
                            onChange={(e) =>
                                form.setData('confirm_name', e.target.value)
                            }
                            autoComplete="off"
                        />
                        <InputError message={form.errors.confirm_name} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={
                                form.processing ||
                                form.data.confirm_name !== name
                            }
                        >
                            {form.processing && <Spinner />}
                            Delete plan and backups
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

BackupPlanPage.layout = {
    breadcrumbs: [{ title: 'Backups', href: index() }],
};

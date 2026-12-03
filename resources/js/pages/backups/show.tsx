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
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import {
    BackupPlanForm,
    type BackupFormOptions,
} from '@/components/backup-plan-form';
import { BackupStatusBadge } from '@/components/backup-status-badge';
import InputError from '@/components/input-error';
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
import { RevealText } from '@/components/reveal-text';
import { useIsAdmin } from '@/hooks/use-is-admin';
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

    return (
        <>
            <Head title={plan.name} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="space-y-1.5">
                        <h1 className="text-[26px] leading-tight font-semibold tracking-[-0.025em] md:text-[30px]">
                            <RevealText text={plan.name} />
                        </h1>
                        <p className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground">
                            {plan.server && (
                                <Link
                                    href={showServer(plan.server.id)}
                                    className="hover:underline"
                                >
                                    {plan.server.name}
                                </Link>
                            )}
                            <span>to {plan.storage?.name}</span>
                            <span>
                                {plan.enabled ? plan.schedule : 'Paused'}, keeps{' '}
                                {plan.keep}
                            </span>
                            {plan.enabled && plan.next_run_at && (
                                <span>Next {timeAgo(plan.next_run_at)}</span>
                            )}
                        </p>
                    </div>
                    {isAdmin && (
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="sm"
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
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setEditing(!editing)}
                            >
                                <Pencil aria-hidden />
                                Edit
                            </Button>
                            <DeletePlan
                                name={plan.name}
                                id={plan.id}
                                count={backups.length}
                            />
                        </div>
                    )}
                </header>

                {editing && (
                    <section className="rounded-xl border bg-card p-5 shadow-card">
                        <BackupPlanForm
                            plan={plan}
                            options={options}
                            onSaved={() => setEditing(false)}
                        />
                    </section>
                )}

                <section className="space-y-3">
                    <h2 className="font-medium">Backups</h2>
                    {backups.length === 0 ? (
                        <p className="rounded-xl border border-dashed p-5 text-sm text-muted-foreground">
                            No backups yet.{' '}
                            {plan.enabled && plan.next_run_at
                                ? `The first runs ${timeAgo(plan.next_run_at)}.`
                                : ''}
                        </p>
                    ) : (
                        <ul className="divide-y rounded-xl border bg-card shadow-card">
                            {backups.map((backup) => (
                                <BackupRow
                                    key={backup.id}
                                    backup={backup}
                                    isAdmin={isAdmin}
                                />
                            ))}
                        </ul>
                    )}
                    <p className="text-xs text-muted-foreground">
                        Only the newest {plan.keep} successful backups are kept;
                        older ones are removed from storage after each new one
                        works.
                    </p>
                </section>
            </div>
        </>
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
        <li className="space-y-3 p-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <BackupStatusBadge status={backup.status} />
                    <span>
                        {backup.created_at &&
                            new Date(backup.created_at).toLocaleString()}
                    </span>
                    <span className="text-muted-foreground">
                        {backup.status === 'running'
                            ? `running for ${duration(backup.created_at, null)}`
                            : `took ${duration(backup.created_at, backup.finished_at)}`}
                        {backup.size_bytes !== null &&
                            `, ${formatBytes(backup.size_bytes)}`}
                        {backup.user && `, started by ${backup.user}`}
                    </span>
                </div>
                <div className="flex items-center gap-1">
                    {backup.task_id && (
                        <Button variant="ghost" size="sm" asChild>
                            <Link href={showTask(backup.task_id)}>Output</Link>
                        </Button>
                    )}
                    {isAdmin && backup.status !== 'running' && (
                        <Button
                            variant="ghost"
                            size="icon"
                            className="text-destructive"
                            onClick={remove}
                            aria-label="Remove this backup"
                        >
                            <Trash2 aria-hidden />
                        </Button>
                    )}
                </div>
            </div>

            {backup.error && (
                <p className="text-sm text-red-600 dark:text-red-400">
                    {backup.error}
                </p>
            )}

            <ul className="space-y-1.5">
                {backup.files.map((file, i) => {
                    const Icon =
                        file.type === 'database' ? Database : FolderArchive;

                    return (
                        <li
                            key={`${file.type}-${file.name}`}
                            className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/40 px-3 py-1.5 text-sm"
                        >
                            <span className="flex min-w-0 items-center gap-2">
                                <Icon
                                    className="size-4 shrink-0 text-muted-foreground"
                                    aria-hidden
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
                            {isAdmin && backup.status === 'succeeded' && (
                                <span className="flex gap-1">
                                    <Button variant="ghost" size="sm" asChild>
                                        <a href={download([backup.id, i]).url}>
                                            <Download aria-hidden />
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
        </li>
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
                <Button size="sm" variant="outline">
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

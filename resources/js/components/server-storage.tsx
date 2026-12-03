import { router } from '@inertiajs/react';
import { Eraser, HardDrive, Lock, Search, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { timeAgo } from '@/lib/format';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { cn } from '@/lib/utils';
import {
    clean as cleanRoute,
    remove as removeRoute,
} from '@/routes/servers/storage';
import { storage as storageRoute } from '@/routes/servers';
import type { ServerDetail } from '@/types';

type StorageScan = {
    disks: {
        mount: string;
        type: string;
        total_bytes: number;
        used_bytes: number;
    }[];
    folders: { path: string; bytes: number }[];
    files: {
        path: string;
        bytes: number;
        modified: number;
        protected: string | null;
        log: boolean;
    }[];
    cleanups: {
        key: string;
        label: string;
        description: string;
        bytes: number;
    }[];
    site_users: Record<string, string>;
};

export function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB', 'TB'];
    let value = bytes / 1024;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${value < 10 ? value.toFixed(1) : Math.round(value)} ${units[unit]}`;
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function request<T>(url: string, init: RequestInit = {}): Promise<T> {
    const response = await fetch(url, {
        ...init,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
        },
    });
    const body = await response.json();

    if (!response.ok) {
        throw new Error(body.message ?? 'The server did not answer.');
    }

    return body as T;
}

/**
 * What fills the server's disk: folders, large files and ready-made clean-ups.
 */
export function ServerStorage({ server }: Readonly<{ server: ServerDetail }>) {
    const isAdmin = useIsAdmin();
    const [scan, setScan] = useState<StorageScan | null>(null);
    const [scanning, setScanning] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);

    async function runScan() {
        setScanning(true);
        setError(null);

        try {
            setScan(await request<StorageScan>(storageRoute(server.id).url));
        } catch (e) {
            setError((e as Error).message);
        } finally {
            setScanning(false);
        }
    }

    // Show the removal in Recent activity, and the new disk figures, without leaving the page.
    function refreshPage() {
        router.reload({ only: ['recentTasks'] });
    }

    async function removeFile(path: string, empty: boolean, bytes: number) {
        const question = empty
            ? `Empty ${path}?\n\nIts contents (${formatBytes(bytes)}) are removed. The file stays, so a program writing to it carries on.`
            : `Delete ${path}?\n\n${formatBytes(bytes)} are freed. This cannot be undone.`;

        if (!window.confirm(question)) {
            return;
        }

        setBusy(path);

        try {
            const result = await request<{ freed_bytes: number }>(
                removeRoute(server.id).url,
                { method: 'POST', body: JSON.stringify({ path, empty }) },
            );
            toast.success(
                `${empty ? 'Emptied' : 'Deleted'} ${path.split('/').pop()}, freeing ${formatBytes(result.freed_bytes)}.`,
            );
            setScan(
                (current) =>
                    current && {
                        ...current,
                        files: current.files.filter((f) => f.path !== path),
                    },
            );
            refreshPage();
        } catch (e) {
            toast.error((e as Error).message);
        } finally {
            setBusy(null);
        }
    }

    async function runCleanup(key: string, label: string, bytes: number) {
        if (
            !window.confirm(
                `Clean up: ${label}?\n\nAbout ${formatBytes(bytes)} is freed.`,
            )
        ) {
            return;
        }

        setBusy(key);

        try {
            const result = await request<{ output: string }>(
                cleanRoute(server.id).url,
                { method: 'POST', body: JSON.stringify({ cleanup: key }) },
            );
            toast.success(result.output || `${label}: done.`);
            refreshPage();
            await runScan();
        } catch (e) {
            toast.error((e as Error).message);
        } finally {
            setBusy(null);
        }
    }

    function owner(path: string): string | null {
        const user = path.match(/^\/home\/([^/]+)\//)?.[1];

        return user ? (scan?.site_users[user] ?? null) : null;
    }

    const largestFolder = Math.max(
        1,
        ...(scan?.folders ?? []).map((f) => f.bytes),
    );
    const reclaimable = (scan?.cleanups ?? []).reduce(
        (sum, c) => sum + c.bytes,
        0,
    );

    return (
        <section className="space-y-5 rounded-xl border bg-card p-5 shadow-card lg:col-span-2">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="space-y-1">
                    <h2 className="font-medium">Storage</h2>
                    <p className="max-w-2xl text-sm text-muted-foreground">
                        Finds what takes up space. Large files are only looked
                        for, and can only be removed, in home folders, logs,
                        caches and temporary folders, never in system folders.
                    </p>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => void runScan()}
                    disabled={scanning}
                >
                    {scanning ? <Spinner /> : <Search aria-hidden />}
                    {scan ? 'Scan again' : 'Scan disk'}
                </Button>
            </div>

            {error && <p className="text-sm text-destructive">{error}</p>}

            {scanning && !scan && (
                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                    <Spinner /> Looking through the disk. On a large disk this
                    takes up to a minute.
                </p>
            )}

            {scan && (
                <div
                    className={cn(
                        'grid gap-6 transition-opacity lg:grid-cols-2',
                        scanning && 'opacity-60',
                    )}
                >
                    <div className="space-y-2">
                        <h3 className="text-sm font-medium">
                            Where the space goes
                        </h3>
                        <ul className="space-y-2 text-sm">
                            {scan.folders.map((folder) => {
                                const site = owner(`${folder.path}/`);

                                return (
                                    <li key={folder.path} className="space-y-1">
                                        <div className="flex items-baseline justify-between gap-3">
                                            <span className="min-w-0 truncate">
                                                <span className="font-mono text-xs">
                                                    {folder.path}
                                                </span>
                                                {site && (
                                                    <span className="ml-2 text-xs text-muted-foreground">
                                                        {site}
                                                    </span>
                                                )}
                                            </span>
                                            <span className="shrink-0 text-xs text-muted-foreground tabular-nums">
                                                {formatBytes(folder.bytes)}
                                            </span>
                                        </div>
                                        <div className="h-1.5 overflow-hidden rounded-full bg-muted">
                                            <div
                                                className="h-full rounded-full bg-sky-500/70"
                                                style={{
                                                    width: `${(folder.bytes / largestFolder) * 100}%`,
                                                }}
                                            />
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>

                    <div className="space-y-2">
                        <h3 className="flex items-baseline justify-between text-sm font-medium">
                            Quick clean-ups
                            {reclaimable > 0 && (
                                <span className="text-xs font-normal text-muted-foreground">
                                    up to {formatBytes(reclaimable)}
                                </span>
                            )}
                        </h3>
                        <ul className="divide-y rounded-lg border text-sm">
                            {scan.cleanups.map((cleanup) => (
                                <li
                                    key={cleanup.key}
                                    className="flex items-start justify-between gap-3 p-3"
                                >
                                    <div className="min-w-0 space-y-0.5">
                                        <p className="font-medium">
                                            {cleanup.label}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {cleanup.description}
                                        </p>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-2">
                                        <span className="text-xs text-muted-foreground tabular-nums">
                                            {formatBytes(cleanup.bytes)}
                                        </span>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            hidden={!isAdmin}
                                            disabled={
                                                busy !== null ||
                                                cleanup.bytes === 0
                                            }
                                            onClick={() =>
                                                void runCleanup(
                                                    cleanup.key,
                                                    cleanup.label,
                                                    cleanup.bytes,
                                                )
                                            }
                                        >
                                            {busy === cleanup.key && (
                                                <Spinner />
                                            )}
                                            Clean
                                        </Button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </div>

                    <div className="space-y-2 lg:col-span-2">
                        <h3 className="text-sm font-medium">
                            Largest files
                            <span className="ml-2 text-xs font-normal text-muted-foreground">
                                over 10 MB, biggest first
                            </span>
                        </h3>
                        {scan.files.length === 0 ? (
                            <p className="flex items-center gap-2 text-sm text-muted-foreground">
                                <HardDrive className="size-4" aria-hidden />
                                No file over 10 MB in these folders.
                            </p>
                        ) : (
                            <div className="overflow-x-auto rounded-lg border">
                                <table className="w-full text-sm">
                                    <thead className="bg-muted/40 text-left text-xs text-muted-foreground">
                                        <tr>
                                            <th className="px-3 py-2 font-normal">
                                                File
                                            </th>
                                            <th className="px-3 py-2 text-right font-normal">
                                                Size
                                            </th>
                                            <th className="hidden px-3 py-2 font-normal sm:table-cell">
                                                Changed
                                            </th>
                                            <th className="px-3 py-2">
                                                <span className="sr-only">
                                                    Actions
                                                </span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {scan.files.map((file) => {
                                            const site = owner(file.path);
                                            const inRelease =
                                                /\/releases\/[^/]+\//.test(
                                                    file.path,
                                                );

                                            return (
                                                <tr key={file.path}>
                                                    <td className="max-w-0 px-3 py-2">
                                                        <p
                                                            className="truncate font-mono text-xs"
                                                            title={file.path}
                                                        >
                                                            {file.path}
                                                        </p>
                                                        {(site ||
                                                            file.protected) && (
                                                            <p className="text-xs text-muted-foreground">
                                                                {site &&
                                                                    `Belongs to ${site}${inRelease ? ', in a release folder: the site may need it' : ''}`}
                                                                {site &&
                                                                    file.protected &&
                                                                    ' · '}
                                                                {file.protected &&
                                                                    `Kept: ${file.protected}`}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right text-xs whitespace-nowrap tabular-nums">
                                                        {formatBytes(
                                                            file.bytes,
                                                        )}
                                                    </td>
                                                    <td className="hidden px-3 py-2 text-xs whitespace-nowrap text-muted-foreground sm:table-cell">
                                                        {timeAgo(
                                                            new Date(
                                                                file.modified *
                                                                    1000,
                                                            ).toISOString(),
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2 text-right whitespace-nowrap">
                                                        {file.protected ? (
                                                            <Lock
                                                                className="ml-auto size-4 text-muted-foreground"
                                                                aria-label={`Kept: ${file.protected}`}
                                                            />
                                                        ) : (
                                                            <div
                                                                className="flex justify-end gap-1"
                                                                hidden={
                                                                    !isAdmin
                                                                }
                                                            >
                                                                {file.log && (
                                                                    <Button
                                                                        type="button"
                                                                        size="sm"
                                                                        variant="ghost"
                                                                        disabled={
                                                                            busy !==
                                                                            null
                                                                        }
                                                                        onClick={() =>
                                                                            void removeFile(
                                                                                file.path,
                                                                                true,
                                                                                file.bytes,
                                                                            )
                                                                        }
                                                                        title="Remove the contents, keep the file"
                                                                    >
                                                                        <Eraser
                                                                            aria-hidden
                                                                        />
                                                                        Empty
                                                                    </Button>
                                                                )}
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    className="text-destructive"
                                                                    disabled={
                                                                        busy !==
                                                                        null
                                                                    }
                                                                    onClick={() =>
                                                                        void removeFile(
                                                                            file.path,
                                                                            false,
                                                                            file.bytes,
                                                                        )
                                                                    }
                                                                >
                                                                    {busy ===
                                                                    file.path ? (
                                                                        <Spinner />
                                                                    ) : (
                                                                        <Trash2
                                                                            aria-hidden
                                                                        />
                                                                    )}
                                                                    Delete
                                                                </Button>
                                                            </div>
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        <p className="text-xs text-muted-foreground">
                            For a log a program is still writing to, use Empty:
                            a deleted log keeps its space until that program
                            restarts. Every removal is listed in Recent
                            activity.
                        </p>
                    </div>
                </div>
            )}
        </section>
    );
}

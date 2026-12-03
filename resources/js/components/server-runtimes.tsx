import { router } from '@inertiajs/react';
import { Plus, Star, Trash2 } from 'lucide-react';
import { useState } from 'react';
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
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { update } from '@/routes/servers/runtimes';
import type {
    RuntimeAction,
    RuntimeVersion,
    ServerDetail,
    ServerRuntimes as Runtimes,
} from '@/types';

type Runtime = 'php' | 'node';

const runtimeNames: Record<Runtime, string> = {
    php: 'PHP',
    node: 'Node.js',
};

const pendingLabels: Record<RuntimeAction, string> = {
    install: 'Installing',
    remove: 'Removing',
    default: 'Switching',
};

/**
 * The PHP and Node.js versions on a server, side by side: several of each can be
 * installed at once, and each site picks the one it runs.
 */
export function ServerRuntimes({
    server,
    runtimes,
}: Readonly<{ server: ServerDetail; runtimes: Runtimes }>) {
    const busy = [...runtimes.php, ...runtimes.node].some(
        (row) => row.pending !== null,
    );

    return (
        <>
            <RuntimeTable
                server={server}
                runtime="php"
                rows={runtimes.php}
                busy={busy}
                description="Each site runs its own PHP version. The default is what the php command, Composer and WP-CLI use."
                className="xl:col-span-12"
            />
            <RuntimeTable
                server={server}
                runtime="node"
                rows={runtimes.node}
                busy={busy}
                description="Node.js sites and builds use the version chosen for the site. The default is what the node command runs."
                className="xl:col-span-12"
            />
        </>
    );
}

function RuntimeTable({
    server,
    runtime,
    rows,
    busy,
    description,
    className,
}: Readonly<{
    server: ServerDetail;
    runtime: Runtime;
    rows: RuntimeVersion[];
    busy: boolean;
    description: string;
    className?: string;
}>) {
    const isAdmin = useIsAdmin();
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState<string | null>(null);
    const [removing, setRemoving] = useState<RuntimeVersion | null>(null);
    const [showOld, setShowOld] = useState(false);

    const name = runtimeNames[runtime];
    // Old versions nobody has installed would only crowd the list.
    const hidden = rows.filter(
        (row) => row.end_of_life && !row.installed && !row.pending,
    );
    const shown = showOld ? rows : rows.filter((row) => !hidden.includes(row));
    const installedCount = rows.filter((row) => row.installed).length;

    function send(action: RuntimeAction, version: string, onDone?: () => void) {
        setError(null);
        setSending(`${action}:${version}`);
        router.post(
            update(server.id).url,
            { runtime, action, version },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(
                        errors.version ?? Object.values(errors)[0] ?? null,
                    ),
                onSuccess: () => onDone?.(),
                onFinish: () => setSending(null),
            },
        );
    }

    return (
        <Panel
            title={`${name} versions`}
            description={description}
            className={className}
            flush
        >
            {error && (
                <p role="alert" className="px-5 pb-3 text-sm text-err">
                    {error}
                </p>
            )}

            <div className="data-table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th className="w-[34%]">Version</th>
                            <th>Status</th>
                            <th className="num">Sites</th>
                            {isAdmin && (
                                <th>
                                    <span className="sr-only">Actions</span>
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {shown.map((row) => (
                            <tr key={row.version}>
                                <td>
                                    <span className="flex items-center gap-2 whitespace-nowrap">
                                        <span className="font-semibold">
                                            {name} {row.version}
                                        </span>
                                        {row.end_of_life && (
                                            <span
                                                title={
                                                    row.supported_until
                                                        ? `No security fixes since ${row.supported_until}`
                                                        : undefined
                                                }
                                            >
                                                <Tag tone="warn">
                                                    End of life
                                                </Tag>
                                            </span>
                                        )}
                                    </span>
                                </td>
                                <td>
                                    <Status row={row} />
                                </td>
                                <td className="num text-muted-foreground">
                                    {row.installed ? row.sites : '—'}
                                </td>
                                {isAdmin && (
                                    <td>
                                        <Actions
                                            row={row}
                                            name={name}
                                            busy={busy || sending !== null}
                                            sending={sending}
                                            onInstall={() =>
                                                send('install', row.version)
                                            }
                                            onDefault={() =>
                                                send('default', row.version)
                                            }
                                            onRemove={() => setRemoving(row)}
                                        />
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <PanelFoot
                action={
                    hidden.length > 0 && (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => setShowOld(!showOld)}
                        >
                            {showOld
                                ? 'Hide end-of-life versions'
                                : `Show end-of-life versions (${hidden.length})`}
                        </Button>
                    )
                }
            >
                {installedCount === 0
                    ? `${name} isn't installed.`
                    : `${installedCount} installed`}
                {busy && ' · Changes wait until the current one has finished.'}
            </PanelFoot>

            <Dialog
                open={removing !== null}
                onOpenChange={(open) => !open && setRemoving(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            Remove {name} {removing?.version}?
                        </DialogTitle>
                        <DialogDescription>
                            {runtime === 'php'
                                ? 'Its packages, extensions and settings are uninstalled from the server. No site uses it.'
                                : 'Its folder, with any packages installed globally with its npm, is deleted from the server. No site uses it.'}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline">Cancel</Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            disabled={sending !== null}
                            onClick={() =>
                                removing &&
                                send('remove', removing.version, () =>
                                    setRemoving(null),
                                )
                            }
                        >
                            {sending !== null && <Spinner />}
                            Remove {name} {removing?.version}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Panel>
    );
}

function Status({ row }: Readonly<{ row: RuntimeVersion }>) {
    if (row.pending) {
        return (
            <Tag tone="info" busy>
                {pendingLabels[row.pending]}
            </Tag>
        );
    }

    if (!row.installed) {
        return <span className="text-muted-foreground">Not installed</span>;
    }

    return (
        <span className="flex items-center gap-2 whitespace-nowrap">
            {row.default ? (
                <Tag tone="lime">Default</Tag>
            ) : (
                <Tag tone="ok">Installed</Tag>
            )}
            <span className="font-mono text-[12px] text-muted-foreground">
                {row.installed}
            </span>
        </span>
    );
}

function Actions({
    row,
    name,
    busy,
    sending,
    onInstall,
    onDefault,
    onRemove,
}: Readonly<{
    row: RuntimeVersion;
    name: string;
    busy: boolean;
    sending: string | null;
    onInstall: () => void;
    onDefault: () => void;
    onRemove: () => void;
}>) {
    if (row.pending) {
        return null;
    }

    if (!row.installed) {
        return (
            <div className="flex justify-end">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    onClick={onInstall}
                    aria-label={`Install ${name} ${row.version}`}
                >
                    {sending === `install:${row.version}` ? (
                        <Spinner />
                    ) : (
                        <Plus aria-hidden />
                    )}
                    Install
                </Button>
            </div>
        );
    }

    const removeBlocked = row.default
        ? 'The default cannot be removed. Make another version the default first.'
        : row.sites > 0
          ? `${row.sites} ${row.sites === 1 ? 'site uses' : 'sites use'} this version. Move ${row.sites === 1 ? 'it' : 'them'} to another version first.`
          : null;

    return (
        <div className="flex justify-end gap-1">
            {!row.default && (
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={busy}
                    onClick={onDefault}
                    aria-label={`Make ${name} ${row.version} the default`}
                >
                    {sending === `default:${row.version}` ? (
                        <Spinner />
                    ) : (
                        <Star aria-hidden />
                    )}
                    Make default
                </Button>
            )}
            <span title={removeBlocked ?? undefined}>
                <Button
                    variant="ghost"
                    size="sm"
                    disabled={busy || removeBlocked !== null}
                    onClick={onRemove}
                    aria-label={`Remove ${name} ${row.version}`}
                    className="text-err hover:text-err"
                >
                    <Trash2 aria-hidden />
                    <span className="sr-only sm:not-sr-only">Remove</span>
                </Button>
            </span>
        </div>
    );
}

import { Form, Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    AlertTriangle,
    Check,
    Copy,
    Database,
    Eraser,
    Globe,
    HardDrive,
    LoaderCircle,
    MemoryStick,
    Power,
    RefreshCw,
    RotateCw,
    Terminal,
    Trash2,
    X,
} from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { KpiRow, KpiTile } from '@/components/kit/kpi-tile';
import { Meter as KitMeter } from '@/components/kit/meter';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { Segmented } from '@/components/kit/segmented';
import { Tag } from '@/components/kit/tag';
import { ServerStatusBadge } from '@/components/server-status-badge';
import { TabBar } from '@/components/tab-bar';
import { TaskProgress } from '@/components/task-progress';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { AlertList } from '@/components/alert-list';
import { ServerMetrics } from '@/components/server-metrics';
import { ServerStorage } from '@/components/server-storage';
import { ServerAgents } from '@/components/server-agents';
import { ServerRuntimes } from '@/components/server-runtimes';
import { ServerUpdates } from '@/components/server-updates';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { timeAgo } from '@/lib/format';
import { sectionEntrance } from '@/lib/motion';
import { cn } from '@/lib/utils';
import {
    check,
    destroy,
    index,
    provision,
    restart as restartRoute,
    stats as statsRoute,
    wipe as wipeRoute,
} from '@/routes/servers';
import { restart } from '@/routes/servers/services';
import { show as showTask } from '@/routes/tasks';
import type {
    AlertSummary,
    Preflight,
    ServerDetail,
    ServerAgents as Agents,
    ServerRuntimes as Runtimes,
    ServerStats,
    TaskDetail,
    TaskSummary,
} from '@/types';
import { isFinished } from '@/types/tasks';

type Props = {
    server: ServerDetail;
    pasteCommand: string | null;
    provisioning: TaskDetail | null;
    restart: RestartInfo | null;
    wipe: WipeTask | null;
    runtimes: Runtimes | null;
    /** Only for owners and admins. */
    agents: Agents | null;
    siteCount: number;
    databaseCount: number;
    recentTasks: TaskSummary[];
    alerts: AlertSummary[];
};

type RestartInfo = {
    task_id: number;
    status: TaskSummary['status'];
    at: string | null;
};

export default function ServerShow({
    server,
    pasteCommand,
    provisioning,
    restart,
    wipe,
    runtimes,
    agents,
    siteCount,
    databaseCount,
    recentTasks,
    alerts,
}: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const busy =
        server.status === 'provisioning' ||
        server.status === 'wiping' ||
        recentTasks.some((task) => !isFinished(task.status));
    const { start, stop } = usePoll(
        3000,
        {
            only: [
                'server',
                'provisioning',
                'restart',
                'wipe',
                'runtimes',
                'agents',
                'siteCount',
                'databaseCount',
                'recentTasks',
                'pasteCommand',
                'alerts',
            ],
        },
        { autoStart: false },
    );

    useEffect(() => {
        if (busy) {
            start();
        } else {
            stop();
        }
    }, [busy, start, stop]);

    const tasksRunning = recentTasks.some((task) => !isFinished(task.status));
    const [tab, setTab] = useState<ServerTab>('overview');
    const tabPanel = useRef<HTMLDivElement>(null);
    const shownTab = useRef(tab);

    // The page entrance brings in the first tab; a tab picked later comes in by itself.
    useLayoutEffect(() => {
        if (shownTab.current === tab || !tabPanel.current) {
            return;
        }

        shownTab.current = tab;

        return sectionEntrance(tabPanel.current);
    }, [tab]);

    const active = server.status === 'active';

    return (
        <>
            <Head title={server.name} />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    eyebrow={<ServerStatusBadge status={server.status} />}
                    title={server.name}
                    description={
                        <span className="flex flex-wrap gap-x-4 gap-y-1">
                            <span className="font-mono">
                                {server.ssh_user}@{server.ip_address}
                                {server.ssh_port !== 22 &&
                                    `:${server.ssh_port}`}
                            </span>
                            {server.os_name && <span>{server.os_name}</span>}
                            {server.provisioned_at && (
                                <span>
                                    Ready since {timeAgo(server.provisioned_at)}
                                </span>
                            )}
                        </span>
                    }
                    actions={
                        isAdmin && (
                            <>
                                {active && <RestartServer server={server} />}
                                {(active || server.status === 'failed') && (
                                    <WipeServer
                                        server={server}
                                        siteCount={siteCount}
                                        databaseCount={databaseCount}
                                    />
                                )}
                                {server.status !== 'wiping' && (
                                    <RemoveServer server={server} />
                                )}
                            </>
                        )
                    }
                />

                {pasteCommand && (
                    <WaitingForKey server={server} command={pasteCommand} />
                )}

                {server.status === 'connecting' && server.preflight && (
                    <PreflightResult
                        server={server}
                        preflight={server.preflight}
                    />
                )}

                {provisioning && (
                    <Provisioning server={server} task={provisioning} />
                )}

                {wipe && <WipeProgress server={server} task={wipe} />}

                {restart && active && (
                    <RestartProgress server={server} restart={restart} />
                )}

                {active ? (
                    <>
                        <Facts
                            server={server}
                            siteCount={siteCount}
                            databaseCount={databaseCount}
                        />

                        {alerts.length > 0 && (
                            <AlertList alerts={alerts} showSubject={false} />
                        )}

                        <Notices server={server} />

                        <TabBar
                            tabs={[
                                ['overview', 'Overview'],
                                ['system', 'System'],
                                ['runtimes', 'PHP & Node.js'],
                                ['storage', 'Storage'],
                                ...(agents
                                    ? [
                                          ['agents', 'AI agents'] as [
                                              ServerTab,
                                              string,
                                          ],
                                      ]
                                    : []),
                                ['activity', 'Activity', recentTasks.length],
                            ]}
                            value={tab}
                            onChange={setTab}
                            label="Server sections"
                        />

                        <div
                            ref={tabPanel}
                            className="grid grid-cols-1 gap-4 xl:grid-cols-12"
                        >
                            {tab === 'overview' && (
                                <>
                                    <Stats
                                        server={server}
                                        className="xl:col-span-7"
                                    />
                                    <ServerUpdates
                                        server={server}
                                        busy={tasksRunning}
                                        className="xl:col-span-5"
                                    />
                                    <ServerMetrics
                                        serverId={server.id}
                                        className="xl:col-span-12"
                                    />
                                </>
                            )}
                            {tab === 'system' && <SystemTab server={server} />}
                            {tab === 'runtimes' && runtimes && (
                                <ServerRuntimes
                                    server={server}
                                    runtimes={runtimes}
                                />
                            )}
                            {tab === 'agents' && agents && (
                                <ServerAgents server={server} agents={agents} />
                            )}
                            {tab === 'storage' && (
                                <ServerStorage
                                    server={server}
                                    className="xl:col-span-12"
                                />
                            )}
                            {tab === 'activity' && (
                                <RecentTasks
                                    tasks={recentTasks}
                                    className="xl:col-span-12"
                                />
                            )}
                        </div>
                    </>
                ) : (
                    recentTasks.length > 0 && (
                        <RecentTasks tasks={recentTasks} />
                    )
                )}
            </div>
        </>
    );
}

type ServerTab =
    | 'overview'
    | 'system'
    | 'runtimes'
    | 'agents'
    | 'storage'
    | 'activity';

ServerShow.layout = {
    breadcrumbs: [{ title: 'Servers', href: index() }],
};

/* Connecting without a password ------------------------------------------- */

function WaitingForKey({
    server,
    command,
}: Readonly<{ server: ServerDetail; command: string }>) {
    const [copied, copy] = useClipboard();
    const [checking, setChecking] = useState(false);

    // Try the key every 5 seconds; the server moves on by itself once the command is pasted.
    useEffect(() => {
        const id = window.setInterval(() => {
            router.post(
                check(server.id).url,
                {},
                {
                    preserveScroll: true,
                    preserveState: true,
                    showProgress: false,
                },
            );
        }, 5000);

        return () => window.clearInterval(id);
    }, [server.id]);

    function checkNow() {
        router.post(
            check(server.id).url,
            { manual: true },
            {
                preserveScroll: true,
                onStart: () => setChecking(true),
                onFinish: () => setChecking(false),
            },
        );
    }

    return (
        <Panel
            title={
                <>
                    <Terminal className="size-4 text-lime-text" aria-hidden />
                    Let the panel in with one command
                </>
            }
            description={
                <>
                    Log in to the server as{' '}
                    <code className="font-mono">{server.ssh_user}</code> the way
                    you normally do (your provider&apos;s web console works too)
                    and run this. It adds the panel&apos;s SSH key and changes
                    nothing else.
                </>
            }
            bodyClassName="space-y-4"
        >
            <div className="relative">
                <pre className="overflow-x-auto rounded-[14px] bg-zinc-950 p-4 pr-24 font-mono text-xs leading-relaxed break-all whitespace-pre-wrap text-zinc-200">
                    {command}
                </pre>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    className="absolute top-2.5 right-2.5"
                    onClick={() => copy(command)}
                >
                    {copied === command ? (
                        <Check aria-hidden />
                    ) : (
                        <Copy aria-hidden />
                    )}
                    {copied === command ? 'Copied' : 'Copy'}
                </Button>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <p
                    className="flex items-center gap-2 text-sm text-muted-foreground"
                    aria-live="polite"
                >
                    <LoaderCircle className="size-4 animate-spin" aria-hidden />
                    Waiting for the key. The panel checks every few seconds.
                </p>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={checkNow}
                    disabled={checking}
                >
                    {checking ? <Spinner /> : <RefreshCw aria-hidden />}
                    Check now
                </Button>
            </div>
        </Panel>
    );
}

/* Preflight ---------------------------------------------------------------- */

const checkIcons = {
    ok: { icon: Check, className: 'bg-ok-tint text-ok' },
    warn: { icon: AlertTriangle, className: 'bg-warn-tint text-warn' },
    fail: { icon: X, className: 'bg-err-tint text-err' },
} as const;

function PreflightResult({
    server,
    preflight,
}: Readonly<{ server: ServerDetail; preflight: Preflight }>) {
    return (
        <Panel
            title={
                preflight.passed
                    ? 'Check before setting up'
                    : "This server can't be set up"
            }
            description={
                preflight.passed
                    ? 'The panel connected, but found something you should know about first.'
                    : 'The panel connected, but the server does not meet the requirements below. Remove it, fix the problem, and connect it again.'
            }
            bodyClassName="space-y-4"
        >
            <ul className="divide-y rounded-[14px] bg-secondary shadow-[inset_0_0_0_1px_var(--border)]">
                {preflight.checks.map((item) => {
                    const { icon: Icon, className } = checkIcons[item.status];

                    return (
                        <li
                            key={item.name}
                            className="flex items-start gap-3 px-3.5 py-3 text-sm"
                        >
                            <span
                                className={cn(
                                    'grid size-6 shrink-0 place-items-center rounded-[7px]',
                                    className,
                                )}
                            >
                                <Icon
                                    className="size-3.5"
                                    aria-label={item.status}
                                />
                            </span>
                            <span className="w-28 shrink-0 pt-0.5 font-semibold">
                                {item.name}
                            </span>
                            <span className="pt-0.5 text-muted-foreground">
                                {item.message}
                            </span>
                        </li>
                    );
                })}
            </ul>

            {!preflight.passed && (
                <div className="flex flex-wrap items-center gap-3">
                    <Button
                        variant="outline"
                        onClick={() =>
                            router.post(
                                check(server.id).url,
                                { manual: true },
                                { preserveScroll: true },
                            )
                        }
                    >
                        <RefreshCw aria-hidden />
                        Check again
                    </Button>
                    <p className="text-sm text-muted-foreground">
                        Fixed the problem, or updated the panel? Run the checks
                        again; setup starts by itself when they pass.
                    </p>
                </div>
            )}

            {preflight.passed && preflight.needs_confirmation && (
                <div className="flex flex-wrap items-center gap-3">
                    <Form
                        {...provision.form(server.id)}
                        options={{ preserveScroll: true }}
                    >
                        {({ processing }) => (
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                Set up anyway
                            </Button>
                        )}
                    </Form>
                    {preflight.checks.some(
                        (item) =>
                            item.name === 'Fresh server' &&
                            item.status === 'warn',
                    ) && <FreshSetup server={server} />}
                </div>
            )}
        </Panel>
    );
}

/**
 * Set up after removing the web and database software already on the server, with its data.
 */
function FreshSetup({ server }: Readonly<{ server: ServerDetail }>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ fresh: true, confirm_name: '', understood: false });
    const missing = !form.data.understood
        ? 'Tick the box to confirm.'
        : form.data.confirm_name !== server.name
          ? `Type ${server.name} to confirm.`
          : null;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(provision(server.id).url, {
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
                <Button variant="outline" className="text-err">
                    <Eraser aria-hidden />
                    Wipe and set up fresh
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>
                            Wipe {server.name} and set it up
                        </DialogTitle>
                        <DialogDescription>
                            The software already on the server is removed with
                            its data, then the panel installs everything as on a
                            new server. It cannot be undone.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-1.5 rounded-[14px] bg-err-tint/50 p-3.5 text-sm shadow-[inset_0_0_0_1px_var(--err-tint)]">
                        <p className="font-semibold">Deleted</p>
                        <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                            <li className="text-destructive">
                                All MySQL, MariaDB, PostgreSQL and Redis data
                            </li>
                            <li>
                                Nginx, Apache, Caddy, PHP, Node.js, Certbot,
                                Supervisor and fail2ban, with their settings and
                                logs
                            </li>
                            <li>
                                The PHP and Node.js package sources and the
                                firewall rules
                            </li>
                        </ul>
                        <p className="pt-2 font-semibold">Kept</p>
                        <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                            <li>
                                Ubuntu, the{' '}
                                <code className="font-mono text-xs">
                                    {server.ssh_user}
                                </code>{' '}
                                login and your SSH keys
                            </li>
                            <li>
                                Files in home folders and{' '}
                                <code className="font-mono text-xs">
                                    /var/www
                                </code>
                                , Docker and its containers
                            </li>
                        </ul>
                        <p className="pt-2 text-muted-foreground">
                            For a completely fresh system, your provider&apos;s
                            &ldquo;Reinstall&rdquo; option is more thorough.
                        </p>
                    </div>

                    <label className="flex items-start gap-3 text-sm">
                        <Checkbox
                            className="mt-0.5"
                            checked={form.data.understood}
                            onCheckedChange={(on) =>
                                form.setData('understood', on === true)
                            }
                        />
                        <span>
                            I understand that the databases and software on{' '}
                            {server.name} are deleted for good.
                            <InputError message={form.errors.understood} />
                        </span>
                    </label>

                    <div className="space-y-2">
                        <Label htmlFor="fresh_confirm_name">
                            Type <strong>{server.name}</strong> to confirm
                        </Label>
                        <Input
                            id="fresh_confirm_name"
                            value={form.data.confirm_name}
                            onChange={(e) =>
                                form.setData('confirm_name', e.target.value)
                            }
                            autoComplete="off"
                        />
                        <InputError message={form.errors.confirm_name} />
                    </div>

                    <DialogFooter className="items-center gap-2">
                        {missing && (
                            <p className="text-sm text-muted-foreground sm:mr-auto">
                                {missing}
                            </p>
                        )}
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing || missing !== null}
                        >
                            {form.processing && <Spinner />}
                            Wipe and set up
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/* Provisioning ------------------------------------------------------------- */

function Provisioning({
    server,
    task,
}: Readonly<{ server: ServerDetail; task: TaskDetail }>) {
    const failed = server.status === 'failed';

    return (
        <section className="space-y-3">
            {failed ? (
                <Alert variant="destructive">
                    <X aria-hidden />
                    <AlertTitle>Setup stopped</AlertTitle>
                    <AlertDescription>
                        <p>{task.error}</p>
                        <p>
                            The output shows where it stopped. Retrying is safe:
                            finished steps pass quickly.
                        </p>
                        <Form
                            {...provision.form(server.id)}
                            options={{ preserveScroll: true }}
                            className="mt-2"
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    size="sm"
                                    disabled={processing}
                                    className="text-foreground"
                                >
                                    <RotateCw
                                        className={cn(
                                            processing && 'animate-spin',
                                        )}
                                        aria-hidden
                                    />
                                    Retry setup
                                </Button>
                            )}
                        </Form>
                    </AlertDescription>
                </Alert>
            ) : (
                <ProgressHead
                    title="Setting up the server"
                    description="This usually takes 3–10 minutes. You can leave this page; setup carries on."
                    taskId={task.id}
                />
            )}
            <TaskProgress task={task} />
        </section>
    );
}

/* Active server ------------------------------------------------------------ */

const softwareLabels: Record<string, string> = {
    nginx: 'Nginx',
    composer: 'Composer',
    node: 'Node.js',
    mysql: 'MySQL',
    postgresql: 'PostgreSQL',
    redis: 'Redis',
    certbot: 'Certbot',
};

/** The figures at the top of a ready server: what runs on it and how full it is. */
function Facts({
    server,
    siteCount,
    databaseCount,
}: Readonly<{
    server: ServerDetail;
    siteCount: number;
    databaseCount: number;
}>) {
    const stats = server.stats;
    const memory =
        stats && stats.memory_total_mb > 0
            ? Math.round((stats.memory_used_mb / stats.memory_total_mb) * 100)
            : null;
    const disk =
        stats && stats.disk_total_gb > 0
            ? Math.round((stats.disk_used_gb / stats.disk_total_gb) * 100)
            : null;

    return (
        <KpiRow>
            <KpiTile
                tone="lime"
                icon={Globe}
                label="Sites"
                value={siteCount}
                foot={
                    siteCount === 0
                        ? 'None on this server yet'
                        : 'On this server'
                }
            />
            <KpiTile
                tone="blue"
                icon={Database}
                label="Databases"
                value={databaseCount}
                foot={databaseCount === 0 ? 'None yet' : 'Made by the panel'}
            />
            <KpiTile
                tone="amber"
                icon={MemoryStick}
                label="Memory in use"
                value={memory === null ? '—' : `${memory}%`}
                foot={
                    stats
                        ? `${(stats.memory_used_mb / 1024).toFixed(1)} of ${(stats.memory_total_mb / 1024).toFixed(1)} GB`
                        : 'Not read yet'
                }
            />
            <KpiTile
                tone="green"
                icon={HardDrive}
                label="Disk in use"
                value={disk === null ? '—' : `${disk}%`}
                foot={
                    stats
                        ? `${stats.disk_used_gb.toFixed(1)} of ${stats.disk_total_gb.toFixed(1)} GB`
                        : 'Not read yet'
                }
            />
        </KpiRow>
    );
}

/** What is installed and running, and how the panel reaches the server. */
function SystemTab({ server }: Readonly<{ server: ServerDetail }>) {
    const php = server.software.php ?? {};
    const node =
        server.software.node_versions ??
        (typeof server.software.node === 'string'
            ? { [server.software.node.split('.')[0]]: server.software.node }
            : {});
    const defaults = server.software.defaults ?? {};
    const others = Object.entries(server.software).filter(
        (entry): entry is [string, string] =>
            entry[0] !== 'php' &&
            entry[0] !== 'node' &&
            typeof entry[1] === 'string',
    );

    const stats = server.stats;
    const serviceState = new Map(
        (stats?.services ?? []).map((s) => [s.name, s]),
    );

    return (
        <>
            <SystemInfo server={server} className="xl:col-span-7" />

            <Panel
                title="Connection"
                description="How the panel logs in"
                className="xl:col-span-5"
            >
                <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2.5 text-sm">
                    <Row label="Address" value={server.ip_address} mono />
                    <Row
                        label="SSH"
                        value={`${server.ssh_user}, port ${server.ssh_port}`}
                    />
                    <Row
                        label="Host key"
                        value={server.host_key_fingerprint ?? 'Not recorded'}
                        mono
                    />
                </dl>
            </Panel>

            <Panel
                title="Software"
                description="Versions installed by the panel"
                className="xl:col-span-5"
            >
                <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2.5 text-sm">
                    {Object.entries(php).map(([version, full]) => (
                        <Row
                            key={`php-${version}`}
                            label={`PHP ${version}`}
                            value={
                                defaults.php === version
                                    ? `${full} (default)`
                                    : full
                            }
                        />
                    ))}
                    {Object.entries(node).map(([major, full]) => (
                        <Row
                            key={`node-${major}`}
                            label={`Node.js ${major}`}
                            value={
                                defaults.node === major
                                    ? `${full} (default)`
                                    : full
                            }
                        />
                    ))}
                    {others.map(([name, version]) => (
                        <Row
                            key={name}
                            label={softwareLabels[name] ?? name}
                            value={version}
                        />
                    ))}
                </dl>
            </Panel>

            <Panel
                title="Services"
                description="Running state, as last read"
                className="xl:col-span-7"
                flush
            >
                <ul className="row-list px-5">
                    {server.services.map((service) => {
                        const state = serviceState.get(service);

                        return (
                            <li key={service}>
                                <span className="flex min-w-0 flex-1 items-center gap-2.5">
                                    <ServiceDot state={state} />
                                    <span className="truncate font-mono text-[12.5px]">
                                        {service}
                                    </span>
                                    {state && state.active !== 'active' && (
                                        <Tag tone="bad">{state.active}</Tag>
                                    )}
                                </span>
                                <Form
                                    {...restart.form(server.id)}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="service"
                                                value={service}
                                            />
                                            <Button
                                                type="submit"
                                                variant="ghost"
                                                size="sm"
                                                disabled={processing}
                                                aria-label={`Restart ${service}`}
                                            >
                                                <RotateCw
                                                    className={cn(
                                                        processing &&
                                                            'animate-spin',
                                                    )}
                                                    aria-hidden
                                                />
                                                Restart
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            </li>
                        );
                    })}
                </ul>
            </Panel>

            {stats?.ports && stats.ports.length > 0 && (
                <Panel
                    title="Open ports"
                    description="Programs listening for connections"
                    className="xl:col-span-5"
                    flush
                >
                    <ul className="row-list px-5">
                        {stats.ports.map((port) => (
                            <li key={`${port.address}-${port.program}`}>
                                <span className="min-w-0 flex-1 truncate font-mono text-[12.5px]">
                                    {port.address}
                                </span>
                                <span className="truncate font-mono text-[12.5px] text-muted-foreground">
                                    {port.program}
                                </span>
                                <span
                                    title={
                                        port.public
                                            ? 'Listens on all addresses. The firewall decides whether it can be reached from outside.'
                                            : 'Only reachable from the server itself'
                                    }
                                >
                                    <Tag tone={port.public ? 'warn' : 'muted'}>
                                        {port.public
                                            ? 'all addresses'
                                            : 'local only'}
                                    </Tag>
                                </span>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            {stats?.processes && stats.processes.length > 0 && (
                <Processes
                    stats={stats}
                    className={
                        stats.ports && stats.ports.length > 0
                            ? 'xl:col-span-7'
                            : 'xl:col-span-5'
                    }
                />
            )}
        </>
    );
}

function Notices({ server }: Readonly<{ server: ServerDetail }>) {
    const isAdmin = useIsAdmin();
    const stats = server.stats;

    if (!stats) {
        return null;
    }

    const notices: {
        tone: 'warn' | 'info';
        text: string;
        action?: ReactNode;
    }[] = [];

    if (stats.reboot_required) {
        notices.push({
            tone: 'warn',
            text: 'A restart is needed to finish installing updates (usually a new kernel). Sites are offline for about a minute while it restarts.',
            action: isAdmin ? (
                <RestartServer server={server} label="Restart now" compact />
            ) : undefined,
        });
    }

    if ((stats.security_updates ?? 0) > 0) {
        notices.push({
            tone: 'warn',
            text: `${stats.security_updates} security ${stats.security_updates === 1 ? 'update is' : 'updates are'} waiting. ${server.update_settings.enabled ? 'They install by themselves each day, or install them now under Updates.' : 'Automatic updates are off: install them under Updates.'}`,
        });
    }

    if (stats.firewall === 'inactive') {
        notices.push({
            tone: 'warn',
            text: 'The firewall (ufw) is off, so every listening port on all addresses can be reached from the internet.',
        });
    }

    if (notices.length === 0) {
        return null;
    }

    return (
        <div className="space-y-2">
            {notices.map((notice) => (
                <div
                    key={notice.text}
                    role="status"
                    className="flex flex-wrap items-start gap-3 rounded-xl border bg-card px-4 py-3 text-sm shadow-card"
                >
                    <span className="grid size-8 shrink-0 place-items-center rounded-[10px] bg-warn-tint text-warn">
                        <AlertTriangle
                            className="size-4"
                            aria-label="Warning"
                        />
                    </span>
                    <p className="min-w-0 flex-1 pt-1.5">{notice.text}</p>
                    {notice.action}
                </div>
            ))}
        </div>
    );
}

function ServiceDot({
    state,
}: Readonly<{ state: { active: string; state: string } | undefined }>) {
    if (!state) {
        return (
            <span
                className="size-2 shrink-0 rounded-full bg-muted-foreground/30"
                title="Not checked yet"
            />
        );
    }

    const running = state.active === 'active';

    return (
        <span
            className={cn(
                'size-2 shrink-0 rounded-full',
                running ? 'bg-ok' : 'bg-err',
            )}
            title={`${state.active} (${state.state})`}
            role="img"
            aria-label={running ? 'Running' : `Not running: ${state.active}`}
        />
    );
}

function SystemInfo({
    server,
    className,
}: Readonly<{ server: ServerDetail; className?: string }>) {
    const stats = server.stats;

    if (!stats?.os) {
        return null;
    }

    const booted =
        stats.uptime_seconds > 0 && server.stats_updated_at
            ? new Date(
                  new Date(server.stats_updated_at).getTime() -
                      stats.uptime_seconds * 1000,
              ).toLocaleString()
            : null;
    const updates =
        stats.updates === null || stats.updates === undefined
            ? 'Not known'
            : stats.updates === 0
              ? 'Up to date'
              : `${stats.updates} waiting${stats.security_updates ? `, ${stats.security_updates} for security` : ''}`;

    return (
        <Panel
            title="System"
            description="The operating system and the machine"
            className={className}
        >
            <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2.5 text-sm">
                <Row label="System" value={stats.os} />
                {stats.hostname && (
                    <Row label="Host name" value={stats.hostname} mono />
                )}
                {stats.kernel && (
                    <Row
                        label="Kernel"
                        value={`${stats.kernel}${stats.arch ? ` (${stats.arch})` : ''}`}
                        mono
                    />
                )}
                {stats.cpu_model && (
                    <Row
                        label="Processor"
                        value={`${stats.cpu_model}, ${stats.cpus} ${stats.cpus === 1 ? 'core' : 'cores'}`}
                    />
                )}
                {stats.virtualization && (
                    <Row
                        label="Runs on"
                        value={virtualizationLabel(stats.virtualization)}
                    />
                )}
                {stats.timezone && (
                    <Row label="Time zone" value={stats.timezone} />
                )}
                {booted && <Row label="Started" value={booted} />}
                <Row label="Updates" value={updates} />
                {stats.firewall && (
                    <Row
                        label="Firewall"
                        value={stats.firewall === 'active' ? 'On (ufw)' : 'Off'}
                    />
                )}
            </dl>
        </Panel>
    );
}

function virtualizationLabel(kind: string): string {
    const names: Record<string, string> = {
        kvm: 'A virtual machine (KVM)',
        qemu: 'A virtual machine (QEMU)',
        vmware: 'A virtual machine (VMware)',
        microsoft: 'A virtual machine (Hyper-V)',
        xen: 'A virtual machine (Xen)',
        amazon: 'A virtual machine (AWS)',
        lxc: 'A container (LXC)',
        docker: 'A container (Docker)',
        wsl: 'Windows Subsystem for Linux',
    };

    return names[kind] ?? kind;
}

/** Details older than this are read again when the page opens. */
const STATS_MAX_AGE_MS = 10 * 60 * 1000;

function Stats({
    server,
    className,
}: Readonly<{ server: ServerDetail; className?: string }>) {
    const stats: ServerStats | null = server.stats;
    const [refreshing, setRefreshing] = useState(false);

    // Read the details in the background when they are missing, old, or from before the
    // page showed system details. Connecting to a distant server takes a few seconds.
    useEffect(() => {
        const updated = server.stats_updated_at
            ? new Date(server.stats_updated_at).getTime()
            : 0;
        const stale = !stats?.os || Date.now() - updated > STATS_MAX_AGE_MS;

        if (!stale) {
            return;
        }

        router.post(
            statsRoute(server.id).url,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setRefreshing(true),
                onFinish: () => setRefreshing(false),
            },
        );
        // Only when the page opens: a failed read must not retry in a loop.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [server.id]);

    // /boot and /boot/efi are small, rarely change and only add noise here; the Storage
    // tab still lists them, and disk alerts still watch them.
    const shownDisks = (stats?.disks ?? []).filter(
        (disk) => disk.mount !== '/boot' && !disk.mount.startsWith('/boot/'),
    );

    return (
        <Panel
            title="Resources"
            description={
                stats
                    ? `Read ${timeAgo(server.stats_updated_at)}`
                    : 'Not read yet'
            }
            className={className}
            action={
                <Form
                    {...statsRoute.form(server.id)}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            type="submit"
                            variant="ghost"
                            size="sm"
                            disabled={processing || refreshing}
                        >
                            <RefreshCw
                                className={cn(
                                    (processing || refreshing) &&
                                        'animate-spin',
                                )}
                                aria-hidden
                            />
                            Refresh
                        </Button>
                    )}
                </Form>
            }
        >
            {stats ? (
                <div className="space-y-4 text-sm">
                    {stats.cpu && (
                        <CpuMeter cpu={stats.cpu} cpus={stats.cpus} />
                    )}
                    <Meter
                        label="Memory"
                        used={stats.memory_used_mb / 1024}
                        total={stats.memory_total_mb / 1024}
                        unit="GB"
                    />
                    {(stats.swap_total_mb ?? 0) > 0 && (
                        <Meter
                            label="Swap"
                            used={(stats.swap_used_mb ?? 0) / 1024}
                            total={(stats.swap_total_mb ?? 0) / 1024}
                            unit="GB"
                        />
                    )}
                    {shownDisks.length > 0 ? (
                        shownDisks.map((disk) => (
                            <Meter
                                key={disk.mount}
                                label={
                                    disk.mount === '/'
                                        ? 'Disk'
                                        : `Disk ${disk.mount}`
                                }
                                used={disk.used_bytes / 1024 ** 3}
                                total={disk.total_bytes / 1024 ** 3}
                                unit="GB"
                            />
                        ))
                    ) : (
                        <Meter
                            label="Disk"
                            used={stats.disk_used_gb}
                            total={stats.disk_total_gb}
                            unit="GB"
                        />
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        <FactTile
                            label={`Load on ${stats.cpus} CPU${stats.cpus === 1 ? '' : 's'}`}
                            value={stats.load
                                .map((n) => n.toFixed(2))
                                .join('  ')}
                            mono
                        />
                        <FactTile
                            label="Uptime"
                            value={uptime(stats.uptime_seconds)}
                        />
                    </div>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Not read yet. Refresh to read them from the server.
                </p>
            )}
        </Panel>
    );
}

function Meter({
    label,
    used,
    total,
    unit,
}: Readonly<{ label: string; used: number; total: number; unit: string }>) {
    const percent = total > 0 ? Math.min(100, (used / total) * 100) : 0;

    return (
        <div className="space-y-1.5">
            <div className="flex justify-between gap-3">
                <span className="font-semibold">{label}</span>
                <span className="text-muted-foreground tabular-nums">
                    {used.toFixed(1)} of {total.toFixed(1)} {unit}
                </span>
            </div>
            <KitMeter value={percent} label={label} />
        </div>
    );
}

function uptime(seconds: number): string {
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);

    if (days > 0) {
        return `${days}d ${hours}h`;
    }

    return hours > 0 ? `${hours}h ${minutes}m` : `${minutes}m`;
}

function CpuMeter({
    cpu,
    cpus,
}: Readonly<{ cpu: NonNullable<ServerStats['cpu']>; cpus: number }>) {
    const parts = [
        { label: 'apps', value: cpu.user, className: 'bg-lime' },
        { label: 'system', value: cpu.system, className: 'bg-cat-2' },
        {
            label: 'waiting for disk',
            value: cpu.iowait,
            className: 'bg-cat-3',
        },
        {
            label: 'taken by the host',
            value: cpu.steal,
            className: 'bg-err',
        },
    ];

    return (
        <div className="space-y-1.5">
            <div className="flex justify-between gap-3">
                <span className="font-semibold">CPU</span>
                <span className="text-muted-foreground tabular-nums">
                    {cpu.busy.toFixed(1)}% busy on {cpus}{' '}
                    {cpus === 1 ? 'core' : 'cores'}
                </span>
            </div>
            <div
                className="flex h-2.5 overflow-hidden rounded-full bg-secondary shadow-[inset_0_0_0_1px_var(--border)]"
                role="meter"
                aria-label="CPU"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={Math.round(cpu.busy)}
            >
                {parts.map((part) => (
                    <div
                        key={part.label}
                        className={part.className}
                        style={{ width: `${Math.min(100, part.value)}%` }}
                    />
                ))}
            </div>
            <p className="flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted-foreground">
                {parts.map((part) => (
                    <span
                        key={part.label}
                        className="inline-flex items-center gap-1"
                    >
                        <span
                            className={cn(
                                'size-1.5 rounded-[2px]',
                                part.className,
                            )}
                            aria-hidden
                        />
                        {part.label} {part.value.toFixed(1)}%
                    </span>
                ))}
            </p>
            {cpu.steal >= 10 && (
                <p className="text-xs text-warn">
                    The host is giving a lot of this server&apos;s CPU time to
                    other machines. On a VPS that usually means the host is
                    overloaded; a different plan or provider helps.
                </p>
            )}
        </div>
    );
}

function Processes({
    stats,
    className,
}: Readonly<{ stats: ServerStats; className?: string }>) {
    const [by, setBy] = useState<'cpu' | 'memory'>(
        stats.cpu_processes && stats.cpu_processes.length > 0
            ? 'cpu'
            : 'memory',
    );
    const rows =
        by === 'cpu' ? (stats.cpu_processes ?? []) : (stats.processes ?? []);

    return (
        <Panel
            title="Processes"
            description="The busiest programs, as last read"
            className={className}
            flush
            action={
                <Segmented
                    label="Sort processes"
                    size="sm"
                    value={by}
                    onChange={setBy}
                    options={[
                        ['cpu', 'CPU now'],
                        ['memory', 'Memory'],
                    ]}
                />
            }
        >
            {rows.length === 0 ? (
                <p className="px-5 pb-5 text-sm text-muted-foreground">
                    Nothing used the CPU while it was measured.
                </p>
            ) : (
                <div className="data-table-wrap">
                    <table className="data-table table-fixed">
                        <thead>
                            <tr>
                                <th scope="col" className="w-[45%]">
                                    Program
                                </th>
                                <th scope="col">User</th>
                                <th scope="col" className="num">
                                    CPU
                                </th>
                                <th scope="col" className="num">
                                    Memory
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((p) => (
                                <tr key={p.pid}>
                                    <td
                                        className="truncate font-mono text-xs"
                                        title={`${p.command} (pid ${p.pid})`}
                                    >
                                        {p.command}
                                    </td>
                                    <td className="truncate text-xs text-muted-foreground">
                                        {p.user}
                                    </td>
                                    <td
                                        className={cn(
                                            'num text-xs',
                                            by === 'memory' &&
                                                'text-muted-foreground',
                                        )}
                                        title={
                                            by === 'cpu'
                                                ? 'Over the half second it was measured. 100% is one full core.'
                                                : 'Average since the program started'
                                        }
                                    >
                                        {p.cpu.toFixed(1)}%
                                    </td>
                                    <td className="num text-xs whitespace-nowrap">
                                        {p.rss_mb.toLocaleString()} MB
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </Panel>
    );
}

function RestartServer({
    server,
    label = 'Restart',
    compact = false,
}: Readonly<{ server: ServerDetail; label?: string; compact?: boolean }>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm_name: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(restartRoute(server.id).url, {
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
                <Button variant="outline" size={compact ? 'sm' : 'default'}>
                    <Power aria-hidden />
                    {label}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>Restart {server.name}?</DialogTitle>
                        <DialogDescription>
                            The server reboots. Every site on it is offline
                            until it has started again, usually within a minute
                            or two. Services the panel set up start by
                            themselves.
                        </DialogDescription>
                    </DialogHeader>
                    {server.stats?.reboot_required && (
                        <p className="text-sm text-muted-foreground">
                            Ubuntu has asked for a restart to finish installing
                            updates.
                        </p>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="restart_confirm_name">
                            Type{' '}
                            <span className="font-mono">{server.name}</span> to
                            confirm
                        </Label>
                        <Input
                            id="restart_confirm_name"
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
                                form.data.confirm_name !== server.name
                            }
                        >
                            {form.processing && <Spinner />}
                            Restart server
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** How long to wait after a restart before asking whether the server is back, and how often. */
const RESTART_FIRST_CHECK_MS = 20_000;
const RESTART_CHECK_EVERY_MS = 10_000;

/**
 * Follows a restart: scheduled, down, then back. The server counts as back once it has
 * answered and its start time is after the restart.
 */
function RestartProgress({
    server,
    restart,
}: Readonly<{ server: ServerDetail; restart: RestartInfo }>) {
    const [now, setNow] = useState(() => Date.now());
    const downAt = restart.at ? new Date(restart.at).getTime() : null;
    const readAt = server.stats_updated_at
        ? new Date(server.stats_updated_at).getTime()
        : 0;
    const startedAt =
        server.stats && readAt
            ? readAt - server.stats.uptime_seconds * 1000
            : 0;
    // A minute's leeway: the clocks of the panel and the server may differ.
    const back =
        downAt !== null && readAt > downAt && startedAt > downAt - 60_000;
    const waiting = restart.status === 'succeeded' && downAt !== null && !back;

    useEffect(() => {
        if (!waiting || downAt === null) {
            return;
        }

        const tick = setInterval(() => setNow(Date.now()), 1000);
        let timer: ReturnType<typeof setTimeout>;

        const check = () => {
            router.post(
                statsRoute(server.id).url,
                { quiet: true },
                {
                    preserveScroll: true,
                    preserveState: true,
                    only: ['server'],
                    onFinish: () => {
                        timer = setTimeout(check, RESTART_CHECK_EVERY_MS);
                    },
                },
            );
        };

        timer = setTimeout(
            check,
            Math.max(0, downAt + RESTART_FIRST_CHECK_MS - Date.now()),
        );

        return () => {
            clearInterval(tick);
            clearTimeout(timer);
        };
    }, [waiting, downAt, server.id]);

    if (restart.status === 'failed') {
        return (
            <Alert variant="destructive">
                <AlertTitle>The restart could not be started</AlertTitle>
                <AlertDescription>
                    <Link
                        href={showTask(restart.task_id)}
                        className="underline underline-offset-2"
                    >
                        See what happened
                    </Link>
                </AlertDescription>
            </Alert>
        );
    }

    if (restart.status === 'pending' || restart.status === 'running') {
        return (
            <p
                role="status"
                className="flex items-center gap-2 rounded-xl border bg-card px-4 py-3 text-sm shadow-card"
            >
                <Spinner /> Scheduling the restart…
            </p>
        );
    }

    if (back) {
        // Only worth saying soon after; later the page simply shows the server.
        if (Date.now() - readAt > 5 * 60_000) {
            return null;
        }

        return (
            <p
                role="status"
                className="flex items-center gap-2 rounded-xl bg-ok-tint px-4 py-3 text-sm text-ok shadow-[inset_0_0_0_1px_var(--ok-tint)]"
            >
                <Check className="size-4" aria-hidden />
                The server is back. It started{' '}
                {Math.max(
                    0,
                    Math.round((startedAt - (downAt ?? startedAt)) / 1000),
                )}{' '}
                seconds after going down.
            </p>
        );
    }

    const seconds = downAt ? Math.max(0, Math.round((now - downAt) / 1000)) : 0;

    return (
        <p
            role="status"
            className="flex flex-wrap items-center gap-2 rounded-xl bg-info-tint px-4 py-3 text-sm text-info shadow-[inset_0_0_0_1px_var(--info-tint)]"
        >
            <LoaderCircle className="size-4 animate-spin" aria-hidden />
            {now < (downAt ?? 0)
                ? 'Restarting in a few seconds…'
                : `Restarting: down for ${seconds} seconds. Waiting for it to answer again…`}
            {seconds > 300 && (
                <span>
                    {' '}
                    This is taking longer than usual. Check the server in your
                    provider&apos;s console.
                </span>
            )}
        </p>
    );
}

/* Wipe --------------------------------------------------------------------- */

type WipePart = 'sites' | 'databases' | 'software';

type WipeTask = TaskDetail & { parts: WipePart[] };

type WipeChoice = {
    id: string;
    parts: WipePart[];
    title: string;
    description: string;
};

function wipeChoices(siteCount: number, databaseCount: number): WipeChoice[] {
    const sites = plural(siteCount, 'site', 'sites');
    const databases = plural(databaseCount, 'database', 'databases');

    return [
        {
            id: 'sites',
            parts: ['sites'],
            title: `Sites only (${sites})`,
            description:
                'Deletes every site with its files, Linux user, certificate and settings. Databases and software stay.',
        },
        {
            id: 'databases',
            parts: ['databases'],
            title: `Databases only (${databases})`,
            description:
                'Deletes the databases the panel created, with their users and data. Sites stay, but stop working if they use one.',
        },
        {
            id: 'empty',
            parts: ['sites', 'databases'],
            title: 'Sites and databases',
            description:
                'Empties the server but keeps the software, so it stays connected and ready for new sites.',
        },
        {
            id: 'everything',
            parts: ['sites', 'databases', 'software'],
            title: 'Everything (full wipe)',
            description:
                'Also uninstalls the software and deletes all database data, then disconnects the panel.',
        },
    ];
}

function plural(count: number, one: string, many: string) {
    return `${count} ${count === 1 ? one : many}`;
}

function WipeServer({
    server,
    siteCount,
    databaseCount,
}: Readonly<{
    server: ServerDetail;
    siteCount: number;
    databaseCount: number;
}>) {
    const [open, setOpen] = useState(false);
    const [choiceId, setChoiceId] = useState<string | null>(null);
    const form = useForm<{
        parts: WipePart[];
        confirm_name: string;
        understood: boolean;
    }>({ parts: [], confirm_name: '', understood: false });

    const choices = wipeChoices(siteCount, databaseCount);
    const choice = choices.find((c) => c.id === choiceId) ?? null;
    const everything = choice?.parts.includes('software') ?? false;
    // What still stands between the user and the button, so a greyed-out button explains itself.
    const missing = !choice
        ? 'Choose what to remove.'
        : !form.data.understood
          ? 'Tick the box to confirm.'
          : form.data.confirm_name !== server.name
            ? `Type ${server.name} to confirm.`
            : null;

    function choose(next: WipeChoice) {
        setChoiceId(next.id);
        form.setData('parts', next.parts);
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(wipeRoute(server.id).url, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                setChoiceId(null);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline" className="text-err">
                    <Eraser aria-hidden />
                    Wipe
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>Wipe {server.name}</DialogTitle>
                        <DialogDescription>
                            Choose what to remove. It cannot be undone.
                        </DialogDescription>
                    </DialogHeader>

                    <fieldset className="space-y-2">
                        <legend className="sr-only">What to remove</legend>
                        {choices.map((option) => (
                            <label
                                key={option.id}
                                className={cn(
                                    'flex cursor-pointer items-start gap-3 rounded-[14px] p-3.5 text-sm transition-colors has-focus-visible:ring-2 has-focus-visible:ring-ring',
                                    choiceId === option.id
                                        ? option.id === 'everything'
                                            ? 'bg-err-tint shadow-[inset_0_0_0_1px_var(--err)]'
                                            : 'bg-lime-soft shadow-[inset_0_0_0_1px_var(--primary)]'
                                        : 'bg-secondary shadow-[inset_0_0_0_1px_var(--border)] hover:bg-wash',
                                )}
                            >
                                <input
                                    type="radio"
                                    name="wipe_choice"
                                    className="mt-1 accent-current"
                                    checked={choiceId === option.id}
                                    onChange={() => choose(option)}
                                />
                                <span className="space-y-0.5">
                                    <span className="block font-semibold">
                                        {option.title}
                                    </span>
                                    <span className="block text-muted-foreground">
                                        {option.description}
                                    </span>
                                </span>
                            </label>
                        ))}
                        <InputError message={form.errors.parts} />
                    </fieldset>

                    {everything && (
                        <div className="space-y-1.5 rounded-[14px] bg-err-tint/50 p-3.5 text-sm shadow-[inset_0_0_0_1px_var(--err-tint)]">
                            <p className="font-semibold">Deleted</p>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    {plural(siteCount, 'site', 'sites')}: code,
                                    uploads,{' '}
                                    <code className="font-mono text-xs">
                                        .env
                                    </code>{' '}
                                    files, Linux users and certificates
                                </li>
                                <li className="text-destructive">
                                    All MySQL, PostgreSQL and Redis data,
                                    including databases the panel did not create
                                </li>
                                <li>
                                    Nginx, PHP, Composer, WP-CLI, Node.js and
                                    npm, MySQL, PostgreSQL, Redis, Certbot,
                                    Supervisor and fail2ban
                                </li>
                                <li>
                                    The PHP and Node.js package sources, the
                                    panel&apos;s swap file and the firewall
                                    rules
                                </li>
                                <li>
                                    The panel&apos;s SSH key, so the panel can
                                    no longer log in
                                </li>
                            </ul>
                            <p className="pt-2 font-semibold">Kept</p>
                            <ul className="list-disc space-y-1 pl-5 text-muted-foreground">
                                <li>
                                    Ubuntu, the{' '}
                                    <code className="font-mono text-xs">
                                        {server.ssh_user}
                                    </code>{' '}
                                    login and your own SSH keys
                                </li>
                                <li>
                                    Files outside the sites, and git, curl and
                                    unzip
                                </li>
                            </ul>
                            <p className="pt-2 text-muted-foreground">
                                For a completely fresh system, your
                                provider&apos;s &ldquo;Reinstall&rdquo; option
                                is more thorough.
                            </p>
                        </div>
                    )}

                    <>
                        <label className="flex items-start gap-3 text-sm">
                            <Checkbox
                                className="mt-0.5"
                                checked={form.data.understood}
                                onCheckedChange={(on) =>
                                    form.setData('understood', on === true)
                                }
                            />
                            <span>
                                I understand that{' '}
                                {!choice
                                    ? 'what I choose above is'
                                    : everything
                                      ? 'every site and all database data on this server is'
                                      : choice.id === 'sites'
                                        ? 'every site on this server is'
                                        : choice.id === 'databases'
                                          ? "the panel's databases on this server are"
                                          : "every site and the panel's databases on this server are"}{' '}
                                deleted for good.
                            </span>
                        </label>
                        <InputError message={form.errors.understood} />

                        <div className="grid gap-2">
                            <Label htmlFor="wipe_confirm_name">
                                Type{' '}
                                <span className="font-mono">{server.name}</span>{' '}
                                to confirm
                            </Label>
                            <Input
                                id="wipe_confirm_name"
                                value={form.data.confirm_name}
                                onChange={(e) =>
                                    form.setData('confirm_name', e.target.value)
                                }
                                autoComplete="off"
                            />
                            <InputError message={form.errors.confirm_name} />
                        </div>
                    </>

                    <DialogFooter className="items-center">
                        {missing && (
                            <p className="mr-auto text-sm text-muted-foreground">
                                {missing}
                            </p>
                        )}
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing || missing !== null}
                        >
                            {form.processing && <Spinner />}
                            {everything
                                ? 'Wipe server'
                                : choice
                                  ? `Remove ${choice.id === 'sites' ? 'sites' : choice.id === 'databases' ? 'databases' : 'sites and databases'}`
                                  : 'Remove'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function WipeProgress({
    server,
    task,
}: Readonly<{ server: ServerDetail; task: WipeTask }>) {
    const full = task.parts.includes('software');
    const wiped = server.status === 'wiped';
    const failed = task.status === 'failed';
    const done = task.status === 'succeeded';

    return (
        <section className="space-y-3">
            {wiped ? (
                <Alert>
                    <Eraser aria-hidden />
                    <AlertTitle>This server is wiped</AlertTitle>
                    <AlertDescription>
                        <p>
                            Everything the panel set up is gone, and the panel
                            can no longer log in. Use Remove to take it off the
                            panel. To manage it again, add it as a new server.
                        </p>
                    </AlertDescription>
                </Alert>
            ) : failed ? (
                <Alert variant="destructive">
                    <X aria-hidden />
                    <AlertTitle>{task.name} stopped</AlertTitle>
                    <AlertDescription>
                        <p>{task.error}</p>
                        <p>
                            Part of it may already be removed. The output shows
                            where it stopped. Running it again is safe: it skips
                            what is already gone.
                        </p>
                    </AlertDescription>
                </Alert>
            ) : done && !full ? (
                <Alert>
                    <Check aria-hidden />
                    <AlertTitle>{task.name}: done</AlertTitle>
                    <AlertDescription>
                        <p>
                            The software is still installed and the server is
                            still connected, ready for new sites.
                        </p>
                    </AlertDescription>
                </Alert>
            ) : (
                <ProgressHead
                    title={task.name}
                    description="You can leave this page; it carries on."
                    taskId={task.id}
                />
            )}
            <TaskProgress task={task} />
        </section>
    );
}

/* Shared ------------------------------------------------------------------- */

function RecentTasks({
    tasks,
    className,
}: Readonly<{ tasks: TaskSummary[]; className?: string }>) {
    return (
        <Panel
            title="Recent activity"
            description="Tasks the panel ran on this server"
            className={className}
            flush
        >
            {tasks.length === 0 ? (
                <p className="px-5 pb-5 text-sm text-muted-foreground">
                    Nothing has run on this server yet.
                </p>
            ) : (
                <ul className="row-list px-5">
                    {tasks.map((task) => (
                        <li key={task.id}>
                            <Link
                                href={showTask(task.id)}
                                className="min-w-0 flex-1 truncate text-sm font-semibold hover:text-lime-text"
                            >
                                {task.name}
                            </Link>
                            <span className="hidden shrink-0 text-[12.5px] text-muted-foreground sm:inline">
                                {timeAgo(task.started_at ?? task.created_at)}
                            </span>
                            <TaskStatusBadge status={task.status} />
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

/** A heading over a running task's output, with a link to the task. */
function ProgressHead({
    title,
    description,
    taskId,
}: Readonly<{ title: string; description: string; taskId: number }>) {
    return (
        <div className="flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 className="flex items-center gap-2 text-[15px] font-semibold">
                    <span className="live-dot mx-0.5" aria-hidden />
                    {title}
                </h2>
                <p className="mt-1 text-[12.5px] text-muted-foreground">
                    {description}
                </p>
            </div>
            <Link
                href={showTask(taskId)}
                className="text-[12.5px] font-semibold text-lime-text hover:underline"
            >
                Task #{taskId}
            </Link>
        </div>
    );
}

/** A sunken tile with a label and a figure. */
function FactTile({
    label,
    value,
    mono,
}: Readonly<{ label: string; value: string; mono?: boolean }>) {
    return (
        <div className="min-w-0 rounded-[14px] bg-secondary p-3.5 shadow-[inset_0_0_0_1px_var(--border)]">
            <div className="truncate text-[12px] text-muted-foreground">
                {label}
            </div>
            <div
                className={cn(
                    'mt-1 truncate text-[17px] font-semibold tabular-nums',
                    mono && 'font-mono text-[15px]',
                )}
            >
                {value}
            </div>
        </div>
    );
}

function Row({
    label,
    value,
    mono,
}: Readonly<{ label: string; value: string; mono?: boolean }>) {
    return (
        <>
            <dt className="text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    'min-w-0 break-all',
                    mono && 'font-mono text-xs leading-5',
                )}
            >
                {value}
            </dd>
        </>
    );
}

function RemoveServer({ server }: Readonly<{ server: ServerDetail }>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm_name: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.delete(destroy(server.id).url, {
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
                <Button variant="outline">
                    <Trash2 aria-hidden />
                    Remove
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>Remove {server.name}?</DialogTitle>
                        <DialogDescription>
                            The panel forgets this server and removes its own
                            SSH key from it. The server itself, its sites and
                            databases keep running.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="confirm_name">
                            Type{' '}
                            <span className="font-mono">{server.name}</span> to
                            confirm
                        </Label>
                        <Input
                            id="confirm_name"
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
                                form.data.confirm_name !== server.name
                            }
                        >
                            {form.processing && <Spinner />}
                            Remove server
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

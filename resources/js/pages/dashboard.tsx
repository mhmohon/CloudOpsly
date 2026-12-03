import { useIsAdmin } from '@/hooks/use-is-admin';
import { Head, Link } from '@inertiajs/react';
import {
    ArrowRight,
    CircleAlert,
    FolderGit2,
    Globe,
    Plus,
    Server,
} from 'lucide-react';
import { ServerStatusBadge } from '@/components/server-status-badge';
import { DeploymentStatusBadge } from '@/components/status-badges';
import { Button } from '@/components/ui/button';
import { RevealText } from '@/components/reveal-text';
import { timeAgo } from '@/lib/format';
import { dashboard } from '@/routes';
import { index as databasesIndex } from '@/routes/databases';
import { show as githubSettings } from '@/routes/github';
import {
    create as createServer,
    index as serversIndex,
    show as showServer,
} from '@/routes/servers';
import {
    create as createSite,
    index as sitesIndex,
    show as showSite,
} from '@/routes/sites';
import { show as showTask } from '@/routes/tasks';
import type {
    DeploymentItem,
    ServerStats,
    ServerStatus,
    TaskSummary,
} from '@/types';

type Props = {
    counts: {
        servers: number;
        servers_active: number;
        sites: number;
        sites_active: number;
        databases: number;
    };
    servers: {
        id: number;
        name: string;
        ip_address: string;
        status: ServerStatus;
        sites_count: number;
        stats: ServerStats | null;
    }[];
    deployments: DeploymentItem[];
    failedTasks: TaskSummary[];
    setup: { github: boolean; publicUrl: boolean };
};

export default function Dashboard({
    counts,
    servers,
    deployments,
    failedTasks,
    setup,
}: Readonly<Props>) {
    const steps = [
        {
            done: counts.servers > 0,
            label: 'Connect a server',
            href: createServer(),
            icon: Server,
        },
        {
            done: setup.github,
            label: 'Connect GitHub',
            href: githubSettings(),
            icon: FolderGit2,
        },
        {
            done: counts.sites > 0,
            label: 'Create a site',
            href: createSite(),
            icon: Globe,
        },
    ];
    const isAdmin = useIsAdmin();
    // Setting the panel up is for owners and admins.
    const gettingStarted = isAdmin && steps.some((step) => !step.done);

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <h1 className="text-[26px] leading-tight font-semibold tracking-[-0.025em] md:text-[30px]">
                    <RevealText text="Dashboard" />
                </h1>

                {gettingStarted && (
                    <section className="rounded-xl border bg-card p-5 shadow-card">
                        <h2 className="font-medium">Get started</h2>
                        <ol className="mt-3 grid gap-2 sm:grid-cols-3">
                            {steps.map((step, i) => (
                                <li key={step.label}>
                                    <Link
                                        href={step.href}
                                        className="flex items-center gap-3 rounded-lg border p-3 text-sm transition-colors hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <span
                                            className={
                                                step.done
                                                    ? 'flex size-6 items-center justify-center rounded-full bg-emerald-500/15 text-xs text-emerald-700 dark:text-emerald-300'
                                                    : 'flex size-6 items-center justify-center rounded-full bg-muted text-xs'
                                            }
                                        >
                                            {step.done ? '✓' : i + 1}
                                        </span>
                                        <span
                                            className={
                                                step.done
                                                    ? 'text-muted-foreground line-through'
                                                    : 'font-medium'
                                            }
                                        >
                                            {step.label}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ol>
                        {setup.github && !setup.publicUrl && (
                            <p className="mt-3 text-sm text-muted-foreground">
                                Deploy on push needs a public URL for the panel.{' '}
                                <Link
                                    href={githubSettings()}
                                    className="underline"
                                >
                                    Set it in GitHub settings
                                </Link>
                                .
                            </p>
                        )}
                    </section>
                )}

                <div className="grid gap-4 sm:grid-cols-3">
                    <Stat
                        label="Servers"
                        value={counts.servers}
                        detail={`${counts.servers_active} ready`}
                        href={serversIndex()}
                    />
                    <Stat
                        label="Sites"
                        value={counts.sites}
                        detail={`${counts.sites_active} live`}
                        href={sitesIndex()}
                    />
                    <Stat
                        label="Databases"
                        value={counts.databases}
                        href={databasesIndex()}
                    />
                </div>

                {failedTasks.length > 0 && (
                    <section className="rounded-xl border border-red-500/30 bg-red-500/5 p-4">
                        <h2 className="flex items-center gap-2 text-sm font-medium text-red-700 dark:text-red-300">
                            <CircleAlert className="size-4" aria-hidden />
                            Failed in the last 24 hours
                        </h2>
                        <ul className="mt-2 space-y-1 text-sm">
                            {failedTasks.map((task) => (
                                <li key={task.id}>
                                    <Link
                                        href={showTask(task.id)}
                                        className="hover:underline"
                                    >
                                        {task.name}
                                    </Link>
                                    <span className="text-muted-foreground">
                                        {' '}
                                        · {task.server?.name} ·{' '}
                                        {timeAgo(
                                            task.finished_at ?? task.created_at,
                                        )}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                <div className="grid gap-6 lg:grid-cols-2">
                    <section className="rounded-xl border bg-card p-4 shadow-card">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="font-medium">Recent deploys</h2>
                            <Button asChild variant="ghost" size="sm">
                                <Link href={createSite()}>
                                    <Plus aria-hidden /> New site
                                </Link>
                            </Button>
                        </div>
                        {deployments.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No deploys yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {deployments.map((d) => (
                                    <li
                                        key={d.id}
                                        className="flex items-center gap-3 py-2 first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0 flex-1">
                                            {d.site && (
                                                <Link
                                                    href={showSite(d.site.id)}
                                                    className="font-medium hover:underline"
                                                >
                                                    {d.site.domain}
                                                </Link>
                                            )}
                                            <p className="truncate text-xs text-muted-foreground">
                                                {d.commit_sha && (
                                                    <span className="font-mono">
                                                        {d.commit_sha.slice(
                                                            0,
                                                            7,
                                                        )}{' '}
                                                    </span>
                                                )}
                                                {d.commit_message ?? d.trigger}
                                                {' · '}
                                                {timeAgo(d.created_at)}
                                            </p>
                                        </div>
                                        <DeploymentStatusBadge
                                            status={d.status}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section className="rounded-xl border bg-card p-4 shadow-card">
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="font-medium">Servers</h2>
                            <Button asChild variant="ghost" size="sm">
                                <Link href={serversIndex()}>
                                    All <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        </div>
                        {servers.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                No servers yet.
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {servers.map((server) => {
                                    const memory =
                                        server.stats &&
                                        server.stats.memory_total_mb > 0
                                            ? Math.round(
                                                  (server.stats.memory_used_mb /
                                                      server.stats
                                                          .memory_total_mb) *
                                                      100,
                                              )
                                            : null;
                                    const disk =
                                        server.stats &&
                                        server.stats.disk_total_gb > 0
                                            ? Math.round(
                                                  (server.stats.disk_used_gb /
                                                      server.stats
                                                          .disk_total_gb) *
                                                      100,
                                              )
                                            : null;

                                    return (
                                        <li
                                            key={server.id}
                                            className="flex items-center gap-3 py-2 first:pt-0 last:pb-0"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <Link
                                                    href={showServer(server.id)}
                                                    className="font-medium hover:underline"
                                                >
                                                    {server.name}
                                                </Link>
                                                <p className="text-xs text-muted-foreground">
                                                    {server.sites_count} site
                                                    {server.sites_count === 1
                                                        ? ''
                                                        : 's'}
                                                    {memory !== null &&
                                                        ` · memory ${memory}%`}
                                                    {disk !== null &&
                                                        ` · disk ${disk}%`}
                                                </p>
                                            </div>
                                            <ServerStatusBadge
                                                status={server.status}
                                            />
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </section>
                </div>
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};

function Stat({
    label,
    value,
    detail,
    href,
}: Readonly<{
    label: string;
    value: number;
    detail?: string;
    href: ReturnType<typeof sitesIndex>;
}>) {
    return (
        <Link
            href={href}
            className="rounded-xl border bg-card p-4 shadow-card transition-[background-color,box-shadow,transform] duration-300 ease-(--ease-out-soft) hover:-translate-y-0.5 hover:bg-accent/40 hover:shadow-card-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
        >
            <p className="text-sm text-muted-foreground">{label}</p>
            <p className="mt-1 text-2xl font-semibold tabular-nums">{value}</p>
            {detail && (
                <p className="text-xs text-muted-foreground">{detail}</p>
            )}
        </Link>
    );
}

import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowRight,
    ArrowUpRight,
    Check,
    CircleAlert,
    Database,
    FolderGit2,
    GitCommitHorizontal,
    Globe,
    Plus,
    Rocket,
    Server,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/kit/empty-state';
import { KpiRow, KpiTile } from '@/components/kit/kpi-tile';
import { Meter } from '@/components/kit/meter';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { Segmented } from '@/components/kit/segmented';
import { Tag } from '@/components/kit/tag';
import { ServerStatusBadge } from '@/components/server-status-badge';
import { DeploymentStatusBadge } from '@/components/status-badges';
import { Button } from '@/components/ui/button';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { useMagnetic } from '@/hooks/use-magnetic';
import { timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { index as alertsIndex } from '@/routes/alerts';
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
import { index as tasksIndex, show as showTask } from '@/routes/tasks';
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
    trend: {
        /** Deploys a day for the last 14 days, oldest first. */
        deploys: number[];
        week: number;
        previousWeek: number;
        weekFailed: number;
    };
    alerts: {
        id: number;
        severity: 'critical' | 'warning';
        title: string;
        message: string;
        opened_at: string;
    }[];
    setup: { github: boolean; publicUrl: boolean };
};

function greeting(): string {
    const hour = new Date().getHours();

    return hour < 5
        ? 'Working late'
        : hour < 12
          ? 'Good morning'
          : hour < 18
            ? 'Good afternoon'
            : 'Good evening';
}

function plural(n: number, word: string): string {
    return `${n} ${word}${n === 1 ? '' : 's'}`;
}

export default function Dashboard({
    counts,
    servers,
    deployments,
    failedTasks,
    trend,
    alerts,
    setup,
}: Readonly<Props>) {
    const { auth } = usePage().props;
    const isAdmin = useIsAdmin();
    const cta = useMagnetic<HTMLButtonElement>();
    const steps = [
        {
            done: counts.servers > 0,
            label: 'Connect a server',
            detail: 'Any fresh Ubuntu server, by IP and root password.',
            href: createServer(),
        },
        {
            done: setup.github,
            label: 'Connect GitHub',
            detail: 'So sites can deploy from your repositories.',
            href: githubSettings(),
        },
        {
            done: counts.sites > 0,
            label: 'Create a site',
            detail: 'Pick a repository and a domain.',
            href: createSite(),
        },
    ];
    // Setting the panel up is for owners and admins.
    const gettingStarted = isAdmin && steps.some((step) => !step.done);
    const firstName = auth.user.name.split(' ')[0];
    const today = new Date().toLocaleDateString(undefined, {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    });
    const change =
        trend.previousWeek > 0
            ? Math.round(
                  ((trend.week - trend.previousWeek) / trend.previousWeek) *
                      100,
              )
            : null;

    return (
        <>
            <Head title="Dashboard" />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title={`${greeting()}, ${firstName}`}
                    description={`${today} · ${plural(counts.servers, 'server')} and ${plural(counts.sites, 'site')}`}
                    className="mb-1"
                    actions={
                        <>
                            {isAdmin && counts.servers > 0 && (
                                <Button asChild variant="outline">
                                    <Link href={createServer()}>
                                        <Server aria-hidden />
                                        Connect server
                                    </Link>
                                </Button>
                            )}
                            <Button asChild ref={cta}>
                                <Link href={createSite()}>
                                    <Plus aria-hidden />
                                    New site
                                </Link>
                            </Button>
                        </>
                    }
                />

                {gettingStarted && (
                    <Panel
                        title={
                            <>
                                <FolderGit2
                                    className="size-4 text-lime-text"
                                    aria-hidden
                                />
                                Get started
                            </>
                        }
                        description={`${steps.filter((s) => s.done).length} of ${steps.length} done`}
                    >
                        <ol className="grid gap-3 md:grid-cols-3">
                            {steps.map((step, i) => (
                                <li key={step.label}>
                                    <Link
                                        href={step.href}
                                        className="group flex h-full items-start gap-3 rounded-[14px] bg-secondary p-3.5 shadow-[inset_0_0_0_1px_var(--border)] transition-colors hover:bg-raised focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        <span
                                            className={cn(
                                                'grid size-8 shrink-0 place-items-center rounded-full text-[12px] font-bold',
                                                step.done
                                                    ? 'bg-ok-tint text-ok'
                                                    : 'bg-lime text-primary-foreground',
                                            )}
                                        >
                                            {step.done ? (
                                                <Check
                                                    className="size-4"
                                                    aria-label="Done"
                                                />
                                            ) : (
                                                i + 1
                                            )}
                                        </span>
                                        <span className="min-w-0">
                                            <span
                                                className={cn(
                                                    'block text-[14px] font-semibold',
                                                    step.done &&
                                                        'text-muted-foreground line-through',
                                                )}
                                            >
                                                {step.label}
                                            </span>
                                            <span className="mt-0.5 block text-[12.5px] text-muted-foreground">
                                                {step.detail}
                                            </span>
                                        </span>
                                        {!step.done && (
                                            <ArrowRight
                                                className="mt-1.5 ml-auto size-4 shrink-0 text-muted-foreground transition-transform group-hover:translate-x-0.5"
                                                aria-hidden
                                            />
                                        )}
                                    </Link>
                                </li>
                            ))}
                        </ol>
                        {setup.github && !setup.publicUrl && (
                            <p className="mt-3 text-[12.5px] text-muted-foreground">
                                Deploy on push needs a public URL for the panel.{' '}
                                <Link
                                    href={githubSettings()}
                                    className="font-semibold text-lime-text hover:underline"
                                >
                                    Set it in GitHub settings
                                </Link>
                                .
                            </p>
                        )}
                    </Panel>
                )}

                <KpiRow>
                    <KpiTile
                        tone="lime"
                        icon={Server}
                        label="Servers"
                        value={counts.servers}
                        href={serversIndex()}
                        foot={
                            counts.servers === 0 ? (
                                'None connected yet'
                            ) : counts.servers_active === counts.servers ? (
                                <Tag tone="ok">All ready</Tag>
                            ) : (
                                <>
                                    <Tag tone="warn">
                                        {counts.servers - counts.servers_active}{' '}
                                        not ready
                                    </Tag>
                                    {counts.servers_active} ready
                                </>
                            )
                        }
                    />
                    <KpiTile
                        tone="blue"
                        icon={Globe}
                        label="Sites"
                        value={counts.sites}
                        href={sitesIndex()}
                        foot={
                            counts.sites === 0
                                ? 'None yet'
                                : `${counts.sites_active} live`
                        }
                    />
                    <KpiTile
                        tone="amber"
                        icon={Rocket}
                        label="Deploys this week"
                        value={trend.week}
                        series={trend.deploys}
                        foot={
                            <>
                                {change !== null && <Change value={change} />}
                                {trend.weekFailed > 0
                                    ? `${trend.weekFailed} failed`
                                    : 'vs last week'}
                            </>
                        }
                    />
                    <KpiTile
                        tone="green"
                        icon={Database}
                        label="Databases"
                        value={counts.databases}
                        href={databasesIndex()}
                        foot="Across all servers"
                    />
                </KpiRow>

                <div className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                    <DeploysPanel
                        trend={trend}
                        deployments={deployments}
                        className="xl:col-span-8"
                    />
                    <AttentionPanel
                        alerts={alerts}
                        failedTasks={failedTasks}
                        className="xl:col-span-4"
                    />
                </div>

                <ServersPanel servers={servers} isAdmin={isAdmin} />
            </div>
        </>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};

/** A change against last time: green going up, red going down, with an arrow. */
function Change({ value }: Readonly<{ value: number }>) {
    const up = value >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;

    return (
        <span
            className={cn(
                'inline-flex h-[22px] items-center gap-1 rounded-[7px] px-1.5 text-[12px] font-semibold tabular-nums',
                up ? 'bg-ok-tint text-pos' : 'bg-err-tint text-err',
            )}
        >
            <Icon className="size-3.5" aria-hidden />
            <span className="sr-only">{up ? 'Up' : 'Down'}</span>
            {Math.abs(value)}%
        </span>
    );
}

function DeploysPanel({
    trend,
    deployments,
    className,
}: Readonly<{
    trend: Props['trend'];
    deployments: DeploymentItem[];
    className?: string;
}>) {
    const [show, setShow] = useState<'all' | 'failed'>('all');
    const rows =
        show === 'all'
            ? deployments
            : deployments.filter((d) => d.status === 'failed');
    const max = Math.max(1, ...trend.deploys);
    const total = trend.deploys.reduce((a, b) => a + b, 0);
    const days = trend.deploys.map((count, i) => {
        const date = new Date();
        date.setDate(date.getDate() - (trend.deploys.length - 1 - i));

        return { count, date };
    });

    return (
        <Panel
            className={className}
            title="Deploys"
            description={`Last 14 days · ${plural(total, 'deploy')}`}
            action={
                <Segmented
                    label="Show deploys"
                    value={show}
                    onChange={setShow}
                    options={[
                        ['all', 'Recent'],
                        ['failed', 'Failed'],
                    ]}
                />
            }
        >
            <figure className="mb-3">
                <div
                    role="img"
                    aria-label={`Deploys a day over the last 14 days, oldest first: ${trend.deploys.join(', ')}.`}
                    className="flex h-[132px] items-end gap-[6px] border-b border-dashed"
                >
                    {days.map(({ count, date }, i) => (
                        <div
                            key={i}
                            title={`${date.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' })}: ${plural(count, 'deploy')}`}
                            className="group flex h-full flex-1 items-end"
                        >
                            <div
                                className={cn(
                                    'w-full rounded-t-[6px] transition-colors',
                                    count === 0
                                        ? 'h-[3px] bg-secondary'
                                        : i === days.length - 1
                                          ? 'bg-chart-1'
                                          : 'bg-chart-1/45 group-hover:bg-chart-1',
                                )}
                                style={
                                    count === 0
                                        ? undefined
                                        : { height: `${(count / max) * 100}%` }
                                }
                            />
                        </div>
                    ))}
                </div>
                <figcaption className="mt-2 flex justify-between text-[11.5px] text-muted-foreground">
                    <span>
                        {days[0]?.date.toLocaleDateString(undefined, {
                            day: 'numeric',
                            month: 'short',
                        })}
                    </span>
                    <span>Today</span>
                </figcaption>
            </figure>

            {rows.length === 0 ? (
                <p className="py-8 text-center text-sm text-muted-foreground">
                    {show === 'failed'
                        ? 'None of the recent deploys failed.'
                        : 'No deploys yet. They show here as sites ship.'}
                </p>
            ) : (
                <ul className="row-list">
                    {rows.map((d) => (
                        <li key={d.id}>
                            <Monogram
                                name={d.site?.domain ?? 'deploy'}
                                icon={GitCommitHorizontal}
                            />
                            <div className="grid min-w-0 flex-1 leading-[1.3]">
                                {d.site ? (
                                    <Link
                                        href={showSite(d.site.id)}
                                        className="truncate text-[14.5px] font-semibold hover:text-lime-text"
                                    >
                                        {d.site.domain}
                                    </Link>
                                ) : (
                                    <b className="truncate text-[14.5px] font-semibold">
                                        A deleted site
                                    </b>
                                )}
                                <small className="truncate text-[12.5px] text-muted-foreground">
                                    {d.commit_sha && (
                                        <span className="font-mono">
                                            {d.commit_sha.slice(0, 7)}{' '}
                                        </span>
                                    )}
                                    {d.commit_message ?? d.trigger}
                                </small>
                            </div>
                            <span className="hidden shrink-0 text-[12.5px] text-muted-foreground sm:block">
                                {timeAgo(d.created_at)}
                            </span>
                            <DeploymentStatusBadge status={d.status} />
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

function AttentionPanel({
    alerts,
    failedTasks,
    className,
}: Readonly<{
    alerts: Props['alerts'];
    failedTasks: TaskSummary[];
    className?: string;
}>) {
    const clear = alerts.length === 0 && failedTasks.length === 0;

    return (
        <Panel
            className={className}
            title={
                <>
                    <span
                        className="live-dot mx-0.5"
                        style={
                            clear
                                ? undefined
                                : { ['--dot' as string]: 'var(--err)' }
                        }
                        aria-hidden
                    />
                    Needs attention
                </>
            }
            description={
                clear
                    ? 'Nothing open right now'
                    : `${plural(alerts.length, 'open alert')} · ${plural(failedTasks.length, 'failed task')} today`
            }
            action={
                <Button
                    asChild
                    variant="outline"
                    size="icon-sm"
                    className="bg-transparent"
                >
                    <Link href={alertsIndex()} aria-label="All alerts">
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            }
        >
            {clear ? (
                <div className="flex flex-col items-center gap-2 py-10 text-center">
                    <span className="grid size-11 place-items-center rounded-[13px] bg-ok-tint text-ok">
                        <Check className="size-5" aria-hidden />
                    </span>
                    <p className="font-semibold">All clear</p>
                    <p className="max-w-[240px] text-[12.5px] text-muted-foreground">
                        No open alerts, and nothing failed in the last 24 hours.
                    </p>
                </div>
            ) : (
                <ul className="row-list">
                    {alerts.map((alert) => (
                        <li key={`alert-${alert.id}`}>
                            <span
                                className={cn(
                                    'grid size-9 shrink-0 place-items-center rounded-[10px]',
                                    alert.severity === 'critical'
                                        ? 'bg-err-tint text-err'
                                        : 'bg-warn-tint text-warn',
                                )}
                            >
                                <TriangleAlert
                                    className="size-4"
                                    aria-label={alert.severity}
                                />
                            </span>
                            <Link
                                href={alertsIndex()}
                                className="grid min-w-0 flex-1 leading-[1.3]"
                            >
                                <b className="truncate text-[14px] font-semibold hover:text-lime-text">
                                    {alert.title}
                                </b>
                                <small className="truncate text-[12.5px] text-muted-foreground">
                                    {alert.message}
                                </small>
                            </Link>
                            <span className="shrink-0 text-[12px] text-muted-foreground">
                                {timeAgo(alert.opened_at)}
                            </span>
                        </li>
                    ))}
                    {failedTasks.map((task) => (
                        <li key={`task-${task.id}`}>
                            <span className="grid size-9 shrink-0 place-items-center rounded-[10px] bg-err-tint text-err">
                                <CircleAlert
                                    className="size-4"
                                    aria-label="Failed"
                                />
                            </span>
                            <Link
                                href={showTask(task.id)}
                                className="grid min-w-0 flex-1 leading-[1.3]"
                            >
                                <b className="truncate text-[14px] font-semibold hover:text-lime-text">
                                    {task.name}
                                </b>
                                <small className="truncate text-[12.5px] text-muted-foreground">
                                    Failed on {task.server?.name}
                                </small>
                            </Link>
                            <span className="shrink-0 text-[12px] text-muted-foreground">
                                {timeAgo(task.finished_at ?? task.created_at)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {!clear && (
                <Link
                    href={failedTasks.length > 0 ? tasksIndex() : alertsIndex()}
                    className="mt-2 inline-flex items-center gap-1.5 text-[12.5px] font-semibold text-lime-text hover:underline"
                >
                    See everything
                    <ArrowRight className="size-3.5" aria-hidden />
                </Link>
            )}
        </Panel>
    );
}

function percent(used: number, total: number): number | null {
    return total > 0 ? Math.round((used / total) * 100) : null;
}

function ServersPanel({
    servers,
    isAdmin,
}: Readonly<{ servers: Props['servers']; isAdmin: boolean }>) {
    if (servers.length === 0) {
        return (
            <EmptyState
                icon={Server}
                title="No servers yet"
                action={
                    isAdmin && (
                        <Button asChild>
                            <Link href={createServer()}>
                                <Plus aria-hidden />
                                Connect your first server
                            </Link>
                        </Button>
                    )
                }
            >
                Connect a fresh Ubuntu server and the panel installs everything
                your sites need.
            </EmptyState>
        );
    }

    return (
        <Panel
            flush
            title="Servers"
            description="Memory and disk, as last read"
            action={
                <Button asChild variant="ghost" size="sm">
                    <Link href={serversIndex()}>
                        All servers
                        <ArrowRight aria-hidden />
                    </Link>
                </Button>
            }
        >
            <div className="data-table-wrap">
                <table className="data-table">
                    <thead>
                        <tr>
                            <th scope="col">Server</th>
                            <th scope="col">Sites</th>
                            <th scope="col" className="w-[22%]">
                                Memory
                            </th>
                            <th scope="col" className="w-[22%]">
                                Disk
                            </th>
                            <th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {servers.map((server) => {
                            const memory = server.stats
                                ? percent(
                                      server.stats.memory_used_mb,
                                      server.stats.memory_total_mb,
                                  )
                                : null;
                            const disk = server.stats
                                ? percent(
                                      server.stats.disk_used_gb,
                                      server.stats.disk_total_gb,
                                  )
                                : null;

                            return (
                                <tr key={server.id}>
                                    <td>
                                        <Link
                                            href={showServer(server.id)}
                                            className="group flex min-w-0 items-center gap-3"
                                        >
                                            <Monogram name={server.name} />
                                            <span className="grid min-w-0 leading-[1.3]">
                                                <b className="truncate font-semibold group-hover:text-lime-text">
                                                    {server.name}
                                                </b>
                                                <small className="font-mono text-[12px] text-muted-foreground">
                                                    {server.ip_address}
                                                </small>
                                            </span>
                                        </Link>
                                    </td>
                                    <td className="tabular-nums">
                                        {server.sites_count}
                                    </td>
                                    <td>
                                        <Usage
                                            value={memory}
                                            label={`${server.name} memory used`}
                                        />
                                    </td>
                                    <td>
                                        <Usage
                                            value={disk}
                                            label={`${server.name} disk used`}
                                        />
                                    </td>
                                    <td>
                                        <ServerStatusBadge
                                            status={server.status}
                                        />
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </Panel>
    );
}

function Usage({
    value,
    label,
}: Readonly<{ value: number | null; label: string }>) {
    if (value === null) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <span className="flex min-w-[140px] items-center gap-3">
            <Meter value={value} label={label} className="flex-1" />
            <span className="w-9 text-right text-[12.5px] tabular-nums">
                {value}%
            </span>
        </span>
    );
}

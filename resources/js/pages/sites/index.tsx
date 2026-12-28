import { Head, Link, router, usePoll } from '@inertiajs/react';
import {
    CircleAlert,
    Globe,
    Lock,
    Plus,
    RefreshCw,
    Search,
    ShieldCheck,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { EmptyState } from '@/components/kit/empty-state';
import { FilterChips } from '@/components/kit/filter-chips';
import { KpiRow, KpiTile } from '@/components/kit/kpi-tile';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import {
    DeploymentStatusBadge,
    SiteStatusBadge,
} from '@/components/status-badges';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useMagnetic } from '@/hooks/use-magnetic';
import { timeAgo } from '@/lib/format';
import {
    browserCache,
    compression,
    create,
    index,
    nginx,
    show,
} from '@/routes/sites';
import { show as showTask } from '@/routes/tasks';
import type {
    DeploymentItem,
    SiteStatus,
    SiteSummary,
    TaskStatus,
} from '@/types';

type NginxTask = {
    id: number;
    status: TaskStatus;
    finished_at: string | null;
};

type Row = SiteSummary & {
    last_deployment: DeploymentItem | null;
    compression: boolean;
    browser_cache: boolean;
    nginx_task: NginxTask | null;
};

function isUpdatingNginx(site: Row): boolean {
    return (
        site.nginx_task?.status === 'pending' ||
        site.nginx_task?.status === 'running'
    );
}

type Filter = 'all' | SiteStatus;

const statusLabels: Record<SiteStatus, string> = {
    active: 'Live',
    creating: 'Setting up',
    failed: 'Setup failed',
    deleting: 'Deleting',
};

function plural(n: number, word: string): string {
    return `${n} ${word}${n === 1 ? '' : 's'}`;
}

export default function SitesIndex({ sites }: Readonly<{ sites: Row[] }>) {
    const cta = useMagnetic<HTMLButtonElement>();
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<Filter>('all');
    const busy = sites.some(
        (site) =>
            site.status === 'creating' ||
            site.status === 'deleting' ||
            isUpdatingNginx(site) ||
            site.last_deployment?.status === 'running' ||
            site.last_deployment?.status === 'queued',
    );
    const { start, stop } = usePoll(
        4000,
        { only: ['sites'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (busy) {
            start();
        } else {
            stop();
        }
    }, [busy, start, stop]);

    const live = sites.filter((site) => site.status === 'active').length;
    const https = sites.filter((site) => site.ssl).length;
    const failing = sites.filter(
        (site) => site.last_deployment?.status === 'failed',
    ).length;

    const chips = useMemo(() => {
        const options: { value: Filter; label: string; count: number }[] = [
            { value: 'all', label: 'All', count: sites.length },
        ];

        for (const status of Object.keys(statusLabels) as SiteStatus[]) {
            const count = sites.filter((site) => site.status === status).length;

            if (count > 0) {
                options.push({
                    value: status,
                    label: statusLabels[status],
                    count,
                });
            }
        }

        return options;
    }, [sites]);

    // A filter whose last site went away falls back to all.
    const activeFilter = chips.some((chip) => chip.value === filter)
        ? filter
        : 'all';
    const needle = query.trim().toLowerCase();
    const shown = sites.filter(
        (site) =>
            (activeFilter === 'all' || site.status === activeFilter) &&
            (needle === '' ||
                site.domain.toLowerCase().includes(needle) ||
                (site.repository ?? '').toLowerCase().includes(needle)),
    );

    return (
        <>
            <Head title="Sites" />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title="Sites"
                    description="Websites hosted on your servers."
                    className="mb-1"
                    actions={
                        sites.length > 0 && (
                            <Button asChild ref={cta}>
                                <Link href={create()}>
                                    <Plus aria-hidden />
                                    New site
                                </Link>
                            </Button>
                        )
                    }
                />

                {sites.length === 0 ? (
                    <EmptyState
                        icon={Globe}
                        title="No sites yet"
                        action={
                            <Button asChild>
                                <Link href={create()}>
                                    <Plus aria-hidden />
                                    Create your first site
                                </Link>
                            </Button>
                        }
                    >
                        Pick a GitHub repository and a domain, and the panel
                        sets up and deploys the site in one click. WordPress
                        installs in one click too.
                    </EmptyState>
                ) : (
                    <>
                        <KpiRow>
                            <KpiTile
                                tone="lime"
                                icon={Globe}
                                label="Sites"
                                value={sites.length}
                                foot={`On ${plural(
                                    new Set(
                                        sites
                                            .map((site) => site.server?.id)
                                            .filter(Boolean),
                                    ).size,
                                    'server',
                                )}`}
                            />
                            <KpiTile
                                tone="green"
                                icon={Globe}
                                label="Live"
                                value={live}
                                foot={
                                    live === sites.length
                                        ? 'Every site is up'
                                        : `${sites.length - live} not live`
                                }
                            />
                            <KpiTile
                                tone="blue"
                                icon={ShieldCheck}
                                label="With HTTPS"
                                value={https}
                                foot={
                                    https === sites.length
                                        ? 'All sites are secure'
                                        : `${sites.length - https} without a certificate`
                                }
                            />
                            <KpiTile
                                tone="amber"
                                icon={CircleAlert}
                                label="Deploys failing"
                                value={failing}
                                foot={
                                    failing === 0
                                        ? 'Last deploys all went through'
                                        : 'Last deploy failed'
                                }
                            />
                        </KpiRow>

                        <div className="flex flex-wrap items-center gap-3">
                            <div className="relative w-full sm:w-72">
                                <Search
                                    className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                                    aria-hidden
                                />
                                <Input
                                    type="search"
                                    value={query}
                                    onChange={(event) =>
                                        setQuery(event.target.value)
                                    }
                                    placeholder="Search domain or repository"
                                    aria-label="Search sites"
                                    className="pl-9"
                                />
                            </div>
                            {chips.length > 2 && (
                                <FilterChips
                                    label="Filter by status"
                                    options={chips}
                                    value={activeFilter}
                                    onChange={setFilter}
                                />
                            )}
                            <span className="ml-auto text-[12.5px] text-muted-foreground tabular-nums">
                                {plural(shown.length, 'site')}
                            </span>
                        </div>

                        <Panel flush className="pt-0">
                            {shown.length === 0 ? (
                                <p className="px-5 py-8 text-center text-sm text-muted-foreground">
                                    No sites match your search.
                                </p>
                            ) : (
                                <div className="data-table-wrap">
                                    <table className="data-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Site</th>
                                                <th scope="col">Server</th>
                                                <th scope="col">Status</th>
                                                <th scope="col">Last deploy</th>
                                                <th scope="col">Compression</th>
                                                <th scope="col">
                                                    Browser cache
                                                </th>
                                                <th scope="col">Nginx</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {shown.map((site) => (
                                                <SiteRow
                                                    key={site.id}
                                                    site={site}
                                                />
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            <PanelFoot>
                                {busy
                                    ? 'Refreshing while a site is busy'
                                    : `${plural(https, 'site')} on HTTPS`}
                            </PanelFoot>
                        </Panel>
                    </>
                )}
            </div>
        </>
    );
}

function SiteRow({ site }: Readonly<{ site: Row }>) {
    return (
        <tr>
            <td>
                <div className="flex min-w-[240px] items-center gap-3">
                    <Monogram name={site.domain} />
                    <div className="min-w-0">
                        <Link
                            href={show(site.id)}
                            className="inline-flex items-center gap-1.5 font-semibold hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {site.ssl && (
                                <Lock
                                    className="size-3.5 text-ok"
                                    aria-label="HTTPS"
                                />
                            )}
                            {site.domain}
                        </Link>
                        <p className="truncate text-[12.5px] text-muted-foreground">
                            {site.type_label}
                            {site.repository && (
                                <>
                                    {' · '}
                                    <span className="font-mono">
                                        {site.repository}
                                    </span>
                                    {site.branch && (
                                        <span className="font-mono">
                                            @{site.branch}
                                        </span>
                                    )}
                                </>
                            )}
                        </p>
                    </div>
                </div>
            </td>
            <td className="whitespace-nowrap text-muted-foreground">
                {site.server?.name}
            </td>
            <td>
                <SiteStatusBadge status={site.status} />
            </td>
            <td className="text-muted-foreground">
                {site.last_deployment ? (
                    <span className="flex flex-wrap items-center gap-2 whitespace-nowrap">
                        <DeploymentStatusBadge
                            status={site.last_deployment.status}
                        />
                        <span className="text-[12.5px]">
                            {timeAgo(site.last_deployment.created_at)}
                        </span>
                    </span>
                ) : (
                    '—'
                )}
            </td>
            <td>
                <NginxSwitch
                    site={site}
                    enabled={site.compression}
                    name="compression"
                    url={compression(site.id).url}
                    title="Compresses CSS, JavaScript, JSON and SVG so pages load faster. Updates Nginx for you; manual edits to this site's Nginx file are replaced."
                />
            </td>
            <td>
                <NginxSwitch
                    site={site}
                    enabled={site.browser_cache}
                    name="browser cache"
                    url={browserCache(site.id).url}
                    title="Browsers keep built CSS, JavaScript and fonts, so returning visitors do not download them again. Pages are never kept. Updates Nginx for you; manual edits to this site's Nginx file are replaced."
                />
            </td>
            <td>
                <NginxUpdate site={site} />
            </td>
        </tr>
    );
}

/** Turns one of the site's Nginx settings on or off; the panel updates Nginx to match. */
function NginxSwitch({
    site,
    enabled,
    name,
    url,
    title,
}: Readonly<{
    site: Row;
    enabled: boolean;
    name: string;
    url: string;
    title: string;
}>) {
    const [sending, setSending] = useState(false);
    const action = enabled ? 'Turn off' : 'Turn on';

    return (
        <div className="flex items-center gap-2 whitespace-nowrap">
            <Tag tone={enabled ? 'ok' : 'muted'}>{enabled ? 'On' : 'Off'}</Tag>
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={
                    sending || isUpdatingNginx(site) || site.status !== 'active'
                }
                aria-label={`${action} ${name} for ${site.domain}`}
                title={title}
                onClick={() =>
                    router.put(
                        url,
                        { enabled: !enabled },
                        {
                            preserveScroll: true,
                            preserveState: true,
                            onStart: () => setSending(true),
                            onFinish: () => setSending(false),
                        },
                    )
                }
            >
                {action}
            </Button>
        </div>
    );
}

/** Rewrites the site's Nginx config from the panel's current one, and shows how the last update went. */
function NginxUpdate({ site }: Readonly<{ site: Row }>) {
    const [sending, setSending] = useState(false);
    const task = site.nginx_task;
    const updating = isUpdatingNginx(site);

    return (
        <div className="flex items-center gap-2 whitespace-nowrap">
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={sending || updating || site.status !== 'active'}
                aria-label={`Update Nginx for ${site.domain}`}
                title="Applies the panel's latest Nginx settings. Manual edits to this site's Nginx file are replaced."
                onClick={() =>
                    router.post(
                        nginx(site.id).url,
                        {},
                        {
                            preserveScroll: true,
                            preserveState: true,
                            onStart: () => setSending(true),
                            onFinish: () => setSending(false),
                        },
                    )
                }
            >
                <RefreshCw aria-hidden />
                Update Nginx
            </Button>
            {task && (
                <Link
                    href={showTask(task.id)}
                    className="inline-flex items-center gap-2 text-[12.5px] text-muted-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    {task.status === 'succeeded' ? (
                        `Updated ${timeAgo(task.finished_at)}`
                    ) : (
                        <TaskStatusBadge status={task.status} />
                    )}
                </Link>
            )}
        </div>
    );
}

SitesIndex.layout = {
    breadcrumbs: [{ title: 'Sites', href: index() }],
};

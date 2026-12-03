import { Head, Link, usePoll } from '@inertiajs/react';
import {
    CircleAlert,
    Globe,
    Lock,
    Plus,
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
import {
    DeploymentStatusBadge,
    SiteStatusBadge,
} from '@/components/status-badges';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useMagnetic } from '@/hooks/use-magnetic';
import { timeAgo } from '@/lib/format';
import { create, index, show } from '@/routes/sites';
import type { DeploymentItem, SiteStatus, SiteSummary } from '@/types';

type Row = SiteSummary & { last_deployment: DeploymentItem | null };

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
        </tr>
    );
}

SitesIndex.layout = {
    breadcrumbs: [{ title: 'Sites', href: index() }],
};

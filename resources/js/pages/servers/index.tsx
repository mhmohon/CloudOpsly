import { Head, Link } from '@inertiajs/react';
import {
    CircleAlert,
    CircleCheck,
    Code,
    Plus,
    Server as ServerIcon,
} from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/kit/empty-state';
import { FilterChips } from '@/components/kit/filter-chips';
import { KpiRow, KpiTile } from '@/components/kit/kpi-tile';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { ServerStatusBadge } from '@/components/server-status-badge';
import { Button } from '@/components/ui/button';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { useMagnetic } from '@/hooks/use-magnetic';
import { create, index, show } from '@/routes/servers';
import type { ServerListItem, ServerStatus } from '@/types';

type Group = 'active' | 'setting-up' | 'failed' | 'wiped';
type Filter = 'all' | Group;

/** Which filter chip a server's status falls under. */
const groups: Record<ServerStatus, Group> = {
    active: 'active',
    connecting: 'setting-up',
    provisioning: 'setting-up',
    failed: 'failed',
    wiping: 'wiped',
    wiped: 'wiped',
};

const groupLabels: [Group, string][] = [
    ['active', 'Active'],
    ['setting-up', 'Setting up'],
    ['failed', 'Failed'],
    ['wiped', 'Wiped'],
];

function plural(n: number, word: string): string {
    return `${n} ${word}${n === 1 ? '' : 's'}`;
}

export default function ServersIndex({
    servers,
}: Readonly<{ servers: ServerListItem[] }>) {
    const cta = useMagnetic<HTMLButtonElement>();
    const isAdmin = useIsAdmin();
    const [filter, setFilter] = useState<Filter>('all');

    const counts: Record<Group, number> = {
        active: 0,
        'setting-up': 0,
        failed: 0,
        wiped: 0,
    };

    for (const server of servers) {
        counts[groups[server.status]] += 1;
    }

    const phpVersions = [...new Set(servers.flatMap((s) => s.php))].sort(
        (a, b) => b.localeCompare(a, undefined, { numeric: true }),
    );
    const rows =
        filter === 'all'
            ? servers
            : servers.filter((server) => groups[server.status] === filter);
    const filterOptions: { value: Filter; label: string; count: number }[] = [
        { value: 'all', label: 'All', count: servers.length },
        ...groupLabels
            .filter(([key]) => counts[key] > 0 || key === filter)
            .map(([key, label]) => ({
                value: key,
                label,
                count: counts[key],
            })),
    ];
    const notReady = servers.length - counts.active;

    return (
        <>
            <Head title="Servers" />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title="Servers"
                    description="Ubuntu servers the panel manages over SSH."
                    actions={
                        isAdmin &&
                        servers.length > 0 && (
                            <Button asChild ref={cta}>
                                <Link href={create()}>
                                    <Plus aria-hidden />
                                    Connect server
                                </Link>
                            </Button>
                        )
                    }
                />

                {servers.length === 0 ? (
                    <EmptyState
                        icon={ServerIcon}
                        title="No servers yet"
                        action={
                            isAdmin && (
                                <Button asChild>
                                    <Link href={create()}>
                                        <Plus aria-hidden />
                                        Connect your first server
                                    </Link>
                                </Button>
                            )
                        }
                    >
                        Create a fresh Ubuntu 26.04 or 24.04 server at any
                        provider, then connect it here with its IP address and
                        root password. The panel installs everything sites need.
                    </EmptyState>
                ) : (
                    <>
                        <KpiRow>
                            <KpiTile
                                tone="lime"
                                icon={ServerIcon}
                                label="Servers"
                                value={servers.length}
                                foot={
                                    notReady === 0 ? (
                                        <Tag tone="ok">All ready</Tag>
                                    ) : (
                                        `${counts.active} ready`
                                    )
                                }
                            />
                            <KpiTile
                                tone="green"
                                icon={CircleCheck}
                                label="Active"
                                value={counts.active}
                                foot="Ready for sites"
                            />
                            <KpiTile
                                tone="amber"
                                icon={CircleAlert}
                                label="Not ready"
                                value={notReady}
                                foot={
                                    counts.failed > 0 ? (
                                        <Tag tone="bad">
                                            {counts.failed} failed
                                        </Tag>
                                    ) : counts['setting-up'] > 0 ? (
                                        `${counts['setting-up']} setting up`
                                    ) : (
                                        'Nothing waiting'
                                    )
                                }
                            />
                            <KpiTile
                                tone="blue"
                                icon={Code}
                                label="PHP versions"
                                value={phpVersions.length}
                                foot={
                                    phpVersions.length > 0
                                        ? phpVersions.join(', ')
                                        : 'None installed yet'
                                }
                            />
                        </KpiRow>

                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <FilterChips
                                label="Filter servers by status"
                                options={filterOptions}
                                value={filter}
                                onChange={setFilter}
                            />
                            <span className="text-[12.5px] text-muted-foreground tabular-nums">
                                {plural(rows.length, 'server')}
                            </span>
                        </div>

                        <Panel flush>
                            <div className="data-table-wrap">
                                <table className="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Server</th>
                                            <th scope="col">System</th>
                                            <th scope="col">PHP</th>
                                            <th scope="col">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((server) => (
                                            <tr key={server.id}>
                                                <td>
                                                    <Link
                                                        href={show(server.id)}
                                                        className="group flex min-w-0 items-center gap-3 rounded-[10px] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                    >
                                                        <Monogram
                                                            name={server.name}
                                                        />
                                                        <span className="grid min-w-0 leading-[1.3]">
                                                            <b className="truncate font-semibold group-hover:text-lime-text">
                                                                {server.name}
                                                            </b>
                                                            <small className="font-mono text-[12px] text-muted-foreground">
                                                                {
                                                                    server.ip_address
                                                                }
                                                            </small>
                                                        </span>
                                                    </Link>
                                                </td>
                                                <td className="whitespace-nowrap">
                                                    {server.os_name ?? (
                                                        <span className="text-muted-foreground">
                                                            Not provisioned yet
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="whitespace-nowrap tabular-nums">
                                                    {server.php.length > 0 ? (
                                                        server.php.join(', ')
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            —
                                                        </span>
                                                    )}
                                                </td>
                                                <td>
                                                    <ServerStatusBadge
                                                        status={server.status}
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            {rows.length === 0 && (
                                <p className="px-5 py-10 text-center text-sm text-muted-foreground">
                                    No servers match this filter.
                                </p>
                            )}
                            <PanelFoot>
                                Showing {rows.length} of{' '}
                                {plural(servers.length, 'server')}
                            </PanelFoot>
                        </Panel>
                    </>
                )}
            </div>
        </>
    );
}

ServersIndex.layout = {
    breadcrumbs: [{ title: 'Servers', href: index() }],
};

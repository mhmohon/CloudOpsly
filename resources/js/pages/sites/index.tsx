import { Head, Link, usePoll } from '@inertiajs/react';
import { Globe, Lock, Plus } from 'lucide-react';
import { useEffect } from 'react';
import Heading from '@/components/heading';
import {
    DeploymentStatusBadge,
    SiteStatusBadge,
} from '@/components/status-badges';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/lib/format';
import { create, index, show } from '@/routes/sites';
import type { DeploymentItem, SiteSummary } from '@/types';
import { useMagnetic } from '@/hooks/use-magnetic';

type Row = SiteSummary & { last_deployment: DeploymentItem | null };

export default function SitesIndex({ sites }: Readonly<{ sites: Row[] }>) {
    const cta = useMagnetic<HTMLButtonElement>();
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

    return (
        <>
            <Head title="Sites" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Sites"
                        description="Websites hosted on your servers."
                    />
                    {sites.length > 0 && (
                        <Button asChild ref={cta}>
                            <Link href={create()}>
                                <Plus aria-hidden />
                                New site
                            </Link>
                        </Button>
                    )}
                </div>

                {sites.length === 0 ? (
                    <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed px-6 py-16 text-center">
                        <Globe
                            className="size-8 text-muted-foreground"
                            aria-hidden
                        />
                        <p className="font-medium">No sites yet</p>
                        <p className="max-w-md text-sm text-muted-foreground">
                            Pick a GitHub repository and a domain, and the panel
                            sets up and deploys the site in one click. WordPress
                            installs in one click too.
                        </p>
                        <Button asChild className="mt-2">
                            <Link href={create()}>
                                <Plus aria-hidden />
                                Create your first site
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card shadow-card">
                        <table className="w-full text-sm">
                            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Site
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Server
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Status
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Last deploy
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {sites.map((site) => (
                                    <tr
                                        key={site.id}
                                        className="hover:bg-muted/30"
                                    >
                                        <td className="px-4 py-3">
                                            <Link
                                                href={show(site.id)}
                                                className="inline-flex items-center gap-1.5 font-medium hover:underline"
                                            >
                                                {site.ssl && (
                                                    <Lock
                                                        className="size-3.5 text-emerald-600"
                                                        aria-label="HTTPS"
                                                    />
                                                )}
                                                {site.domain}
                                            </Link>
                                            <p className="text-xs text-muted-foreground">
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
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {site.server?.name}
                                        </td>
                                        <td className="px-4 py-3">
                                            <SiteStatusBadge
                                                status={site.status}
                                            />
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {site.last_deployment ? (
                                                <span className="flex flex-wrap items-center gap-2">
                                                    <DeploymentStatusBadge
                                                        status={
                                                            site.last_deployment
                                                                .status
                                                        }
                                                    />
                                                    {timeAgo(
                                                        site.last_deployment
                                                            .created_at,
                                                    )}
                                                </span>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </>
    );
}

SitesIndex.layout = {
    breadcrumbs: [{ title: 'Sites', href: index() }],
};

import { Head, Link, usePoll } from '@inertiajs/react';
import { BellOff, CheckCircle2, History } from 'lucide-react';
import { useState } from 'react';
import { AlertList } from '@/components/alert-list';
import { EmptyState } from '@/components/kit/empty-state';
import { FilterChips } from '@/components/kit/filter-chips';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { index } from '@/routes/alerts';
import { edit as monitoringSettings } from '@/routes/monitoring';
import type { AlertSummary } from '@/types';

type Props = {
    open: AlertSummary[];
    resolved: AlertSummary[];
    monitoring: boolean;
};

export default function Alerts({
    open,
    resolved,
    monitoring,
}: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const [show, setShow] = useState<'open' | 'resolved'>('open');
    usePoll(60_000);

    const critical = open.filter((a) => a.severity === 'critical').length;
    const alerts = show === 'open' ? open : resolved;

    return (
        <>
            <Head title="Alerts" />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title="Alerts"
                    description="Every five minutes the panel checks each server's disk, memory, CPU and services, whether each site answers, and when its certificate expires. Failed backups show here too."
                />

                {!monitoring && (
                    <p className="flex items-start gap-2.5 rounded-[14px] bg-warn-tint px-3.5 py-3 text-sm text-warn">
                        <BellOff
                            className="mt-0.5 size-4 shrink-0"
                            aria-hidden
                        />
                        <span>
                            Monitoring is turned off, so nothing new is checked.{' '}
                            {isAdmin && (
                                <Link
                                    href={monitoringSettings()}
                                    className="font-semibold underline underline-offset-2"
                                >
                                    Turn it on
                                </Link>
                            )}
                        </span>
                    </p>
                )}

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <FilterChips
                        label="Show alerts"
                        value={show}
                        onChange={setShow}
                        options={[
                            {
                                value: 'open',
                                label: 'Open',
                                count: open.length,
                            },
                            {
                                value: 'resolved',
                                label: 'Recently resolved',
                                count: resolved.length,
                            },
                        ]}
                    />
                    {show === 'open' && open.length > 0 && (
                        <span className="text-[12.5px] text-muted-foreground">
                            {critical} critical, {open.length - critical}{' '}
                            {open.length - critical === 1
                                ? 'warning'
                                : 'warnings'}
                        </span>
                    )}
                </div>

                {alerts.length === 0 ? (
                    show === 'open' ? (
                        <EmptyState
                            icon={CheckCircle2}
                            title="Nothing needs attention"
                        >
                            Alerts appear here as soon as a check fails.
                        </EmptyState>
                    ) : (
                        <EmptyState icon={History} title="Nothing resolved yet">
                            Alerts move here once their check passes again.
                        </EmptyState>
                    )
                ) : (
                    <Panel
                        title={show === 'open' ? 'Open' : 'Recently resolved'}
                        description={`${alerts.length} ${alerts.length === 1 ? 'alert' : 'alerts'}`}
                        bodyClassName="-mb-2"
                    >
                        <AlertList alerts={alerts} flat />
                    </Panel>
                )}
            </div>
        </>
    );
}

Alerts.layout = {
    breadcrumbs: [{ title: 'Alerts', href: index() }],
};

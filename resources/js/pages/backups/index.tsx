import { Head, Link } from '@inertiajs/react';
import { Archive, Plus } from 'lucide-react';
import { useState } from 'react';
import {
    BackupPlanForm,
    type BackupFormOptions,
    type BackupPlanData,
} from '@/components/backup-plan-form';
import { BackupStatusBadge } from '@/components/backup-status-badge';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { timeAgo } from '@/lib/format';
import { formatBytes } from '@/lib/json';
import { index, show } from '@/routes/backups';
import type { BackupRun } from '@/types';

export type PlanSummary = BackupPlanData & {
    server: { id: number; name: string } | null;
    storage: { id: number; name: string } | null;
    schedule: string;
    next_run_at: string | null;
    last_run_at: string | null;
};

type Props = BackupFormOptions & {
    plans: (PlanSummary & { latest: BackupRun | null })[];
};

export default function Backups({ plans, ...options }: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const [creating, setCreating] = useState(plans.length === 0);

    return (
        <>
            <Head title="Backups" />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Backups"
                        description="Databases and site files, copied to your own S3-compatible storage on a schedule. A backup that fails raises an alert."
                    />
                    {isAdmin && !creating && (
                        <Button size="sm" onClick={() => setCreating(true)}>
                            <Plus aria-hidden />
                            New plan
                        </Button>
                    )}
                </div>

                {plans.length > 0 && (
                    <ul className="divide-y rounded-xl border bg-card shadow-card">
                        {plans.map((plan) => (
                            <li key={plan.id}>
                                <Link
                                    href={show(plan.id)}
                                    className="flex flex-wrap items-center gap-x-4 gap-y-1 p-4 hover:bg-muted/40"
                                >
                                    <Archive
                                        className="size-4 shrink-0 text-muted-foreground"
                                        aria-hidden
                                    />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">
                                            {plan.name}
                                            {!plan.enabled && (
                                                <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                    paused
                                                </span>
                                            )}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {plan.server?.name} →{' '}
                                            {plan.storage?.name} ·{' '}
                                            {plan.databases.length}{' '}
                                            {plan.databases.length === 1
                                                ? 'database'
                                                : 'databases'}
                                            , {plan.sites.length}{' '}
                                            {plan.sites.length === 1
                                                ? 'site'
                                                : 'sites'}{' '}
                                            · {plan.schedule}, keeps {plan.keep}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3 text-xs text-muted-foreground">
                                        {plan.latest ? (
                                            <>
                                                <span>
                                                    {timeAgo(
                                                        plan.latest.created_at,
                                                    )}
                                                    {plan.latest.size_bytes !==
                                                        null &&
                                                        `, ${formatBytes(plan.latest.size_bytes)}`}
                                                </span>
                                                <BackupStatusBadge
                                                    status={plan.latest.status}
                                                />
                                            </>
                                        ) : (
                                            <span>
                                                First run{' '}
                                                {timeAgo(plan.next_run_at)}
                                            </span>
                                        )}
                                    </div>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}

                {isAdmin && creating && (
                    <section className="space-y-4 rounded-xl border bg-card p-5 shadow-card">
                        <h2 className="font-medium">New backup plan</h2>
                        {options.servers.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                Add a server first.
                            </p>
                        ) : (
                            <BackupPlanForm options={options} />
                        )}
                    </section>
                )}

                {!isAdmin && plans.length === 0 && (
                    <p className="rounded-xl border border-dashed p-5 text-sm text-muted-foreground">
                        No backups are set up. An owner or admin can create a
                        plan.
                    </p>
                )}
            </div>
        </>
    );
}

Backups.layout = {
    breadcrumbs: [{ title: 'Backups', href: index() }],
};

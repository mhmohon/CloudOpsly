import { Head, Link } from '@inertiajs/react';
import {
    Archive,
    CircleCheck,
    Database,
    FolderArchive,
    Plus,
} from 'lucide-react';
import { useState } from 'react';
import {
    BackupPlanForm,
    type BackupFormOptions,
    type BackupPlanData,
} from '@/components/backup-plan-form';
import { BackupStatusBadge } from '@/components/backup-status-badge';
import { EmptyState } from '@/components/kit/empty-state';
import { KpiRow, KpiTile } from '@/components/kit/kpi-tile';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { useMagnetic } from '@/hooks/use-magnetic';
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

function plural(n: number, word: string): string {
    return `${n} ${word}${n === 1 ? '' : 's'}`;
}

export default function Backups({ plans, ...options }: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const cta = useMagnetic<HTMLButtonElement>();
    const [creating, setCreating] = useState(plans.length === 0);
    const paused = plans.filter((plan) => !plan.enabled).length;
    const failing = plans.filter(
        (plan) => plan.latest?.status === 'failed',
    ).length;
    const healthy = plans.filter(
        (plan) => plan.latest?.status === 'succeeded',
    ).length;
    const databases = plans.reduce((n, plan) => n + plan.databases.length, 0);
    const sites = plans.reduce((n, plan) => n + plan.sites.length, 0);

    return (
        <>
            <Head title="Backups" />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title="Backups"
                    description="Databases and site files, copied to your own S3-compatible storage on a schedule. A backup that fails raises an alert."
                    actions={
                        isAdmin &&
                        !creating && (
                            <Button ref={cta} onClick={() => setCreating(true)}>
                                <Plus aria-hidden />
                                New plan
                            </Button>
                        )
                    }
                />

                {plans.length > 0 && (
                    <>
                        <KpiRow>
                            <KpiTile
                                tone="lime"
                                icon={Archive}
                                label="Plans"
                                value={plans.length}
                                foot={
                                    paused === 0
                                        ? 'All on schedule'
                                        : `${paused} paused`
                                }
                            />
                            <KpiTile
                                tone="green"
                                icon={CircleCheck}
                                label="Last run worked"
                                value={healthy}
                                foot={
                                    failing > 0 ? (
                                        <Tag tone="bad">{failing} failed</Tag>
                                    ) : (
                                        'No failures'
                                    )
                                }
                            />
                            <KpiTile
                                tone="blue"
                                icon={Database}
                                label="Databases covered"
                                value={databases}
                            />
                            <KpiTile
                                tone="amber"
                                icon={FolderArchive}
                                label="Sites covered"
                                value={sites}
                            />
                        </KpiRow>

                        <Panel
                            flush
                            title="Plans"
                            description={plural(plans.length, 'plan')}
                        >
                            <div className="data-table-wrap">
                                <table className="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Plan</th>
                                            <th scope="col">Covers</th>
                                            <th scope="col">Schedule</th>
                                            <th scope="col">Last backup</th>
                                            <th scope="col">Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {plans.map((plan) => (
                                            <tr key={plan.id}>
                                                <td>
                                                    <Link
                                                        href={show(plan.id)}
                                                        className="group flex min-w-0 items-center gap-3"
                                                    >
                                                        <Monogram
                                                            name={plan.name}
                                                            icon={Archive}
                                                        />
                                                        <span className="grid min-w-0 leading-[1.3]">
                                                            <b className="truncate font-semibold group-hover:text-lime-text">
                                                                {plan.name}
                                                            </b>
                                                            <small className="truncate text-[12px] text-muted-foreground">
                                                                {
                                                                    plan.server
                                                                        ?.name
                                                                }{' '}
                                                                →{' '}
                                                                {
                                                                    plan.storage
                                                                        ?.name
                                                                }
                                                            </small>
                                                        </span>
                                                    </Link>
                                                </td>
                                                <td className="whitespace-nowrap text-muted-foreground">
                                                    {plural(
                                                        plan.databases.length,
                                                        'database',
                                                    )}
                                                    ,{' '}
                                                    {plural(
                                                        plan.sites.length,
                                                        'site',
                                                    )}
                                                </td>
                                                <td className="whitespace-nowrap">
                                                    {plan.enabled ? (
                                                        plan.schedule
                                                    ) : (
                                                        <Tag tone="muted">
                                                            Paused
                                                        </Tag>
                                                    )}
                                                    <span className="block text-[12px] text-muted-foreground">
                                                        keeps {plan.keep}
                                                    </span>
                                                </td>
                                                <td className="whitespace-nowrap text-muted-foreground">
                                                    {plan.latest ? (
                                                        <>
                                                            {timeAgo(
                                                                plan.latest
                                                                    .created_at,
                                                            )}
                                                            {plan.latest
                                                                .size_bytes !==
                                                                null &&
                                                                `, ${formatBytes(plan.latest.size_bytes)}`}
                                                        </>
                                                    ) : (
                                                        <>
                                                            First run{' '}
                                                            {timeAgo(
                                                                plan.next_run_at,
                                                            )}
                                                        </>
                                                    )}
                                                </td>
                                                <td>
                                                    {plan.latest ? (
                                                        <BackupStatusBadge
                                                            status={
                                                                plan.latest
                                                                    .status
                                                            }
                                                        />
                                                    ) : (
                                                        <Tag tone="muted">
                                                            Not run yet
                                                        </Tag>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </Panel>
                    </>
                )}

                {isAdmin && creating && (
                    <Panel
                        title="New backup plan"
                        description="Pick what to copy, where to, and how often."
                        className="w-full max-w-3xl"
                    >
                        {options.servers.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                Add a server first.
                            </p>
                        ) : (
                            <BackupPlanForm options={options} />
                        )}
                    </Panel>
                )}

                {!isAdmin && plans.length === 0 && (
                    <EmptyState icon={Archive} title="No backups are set up">
                        An owner or admin can create a plan.
                    </EmptyState>
                )}
            </div>
        </>
    );
}

Backups.layout = {
    breadcrumbs: [{ title: 'Backups', href: index() }],
};

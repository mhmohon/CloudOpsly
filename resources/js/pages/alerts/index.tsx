import { Head, Link, usePoll } from '@inertiajs/react';
import { BellOff, CheckCircle2 } from 'lucide-react';
import { AlertList } from '@/components/alert-list';
import Heading from '@/components/heading';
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
    usePoll(60_000);

    return (
        <>
            <Head title="Alerts" />
            <div className="flex flex-1 flex-col gap-8 p-4 md:p-6">
                <Heading
                    title="Alerts"
                    description="Every five minutes the panel checks each server's disk, memory, CPU and services, whether each site answers, and when its certificate expires. Failed backups show here too."
                />

                {!monitoring && (
                    <p className="flex items-start gap-2 rounded-lg border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-sm text-amber-900 dark:text-amber-200">
                        <BellOff
                            className="mt-0.5 size-4 shrink-0"
                            aria-hidden
                        />
                        <span>
                            Monitoring is turned off, so nothing new is checked.{' '}
                            {isAdmin && (
                                <Link
                                    href={monitoringSettings()}
                                    className="underline underline-offset-2"
                                >
                                    Turn it on
                                </Link>
                            )}
                        </span>
                    </p>
                )}

                <section className="space-y-3">
                    <h2 className="font-medium">
                        Open{open.length > 0 && ` (${open.length})`}
                    </h2>
                    {open.length === 0 ? (
                        <p className="flex items-center gap-2 rounded-xl border border-dashed p-5 text-sm text-muted-foreground">
                            <CheckCircle2
                                className="size-4 text-emerald-600 dark:text-emerald-400"
                                aria-hidden
                            />
                            Nothing needs attention.
                        </p>
                    ) : (
                        <AlertList alerts={open} />
                    )}
                </section>

                {resolved.length > 0 && (
                    <section className="space-y-3">
                        <h2 className="font-medium">Recently resolved</h2>
                        <AlertList alerts={resolved} />
                    </section>
                )}
            </div>
        </>
    );
}

Alerts.layout = {
    breadcrumbs: [{ title: 'Alerts', href: index() }],
};

import { Link } from '@inertiajs/react';
import { AlertOctagon, AlertTriangle, CheckCircle2 } from 'lucide-react';
import { duration, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { show as showServer } from '@/routes/servers';
import { show as showSite } from '@/routes/sites';
import type { AlertSummary } from '@/types';

/**
 * Alerts from the monitor, each with what it is about and since when.
 */
export function AlertList({
    alerts,
    showSubject = true,
}: Readonly<{ alerts: AlertSummary[]; showSubject?: boolean }>) {
    return (
        <ul className="divide-y rounded-xl border bg-card shadow-card">
            {alerts.map((alert) => {
                const resolved = alert.resolved_at !== null;
                const Icon = resolved
                    ? CheckCircle2
                    : alert.severity === 'critical'
                      ? AlertOctagon
                      : AlertTriangle;

                return (
                    <li key={alert.id} className="flex gap-3 p-4">
                        <Icon
                            className={cn(
                                'mt-0.5 size-4 shrink-0',
                                resolved
                                    ? 'text-emerald-600 dark:text-emerald-400'
                                    : alert.severity === 'critical'
                                      ? 'text-red-600 dark:text-red-400'
                                      : 'text-amber-600 dark:text-amber-400',
                            )}
                            aria-hidden
                        />
                        <div className="min-w-0 flex-1 space-y-1">
                            <p className="flex flex-wrap items-center gap-x-2 text-sm font-medium">
                                {alert.title}
                                <span
                                    className={cn(
                                        'rounded px-1.5 py-0.5 text-[11px] font-normal',
                                        resolved
                                            ? 'bg-muted text-muted-foreground'
                                            : alert.severity === 'critical'
                                              ? 'bg-red-500/10 text-red-700 dark:text-red-300'
                                              : 'bg-amber-500/15 text-amber-800 dark:text-amber-300',
                                    )}
                                >
                                    {resolved
                                        ? 'Resolved'
                                        : alert.severity === 'critical'
                                          ? 'Critical'
                                          : 'Warning'}
                                </span>
                            </p>
                            {!resolved && (
                                <p className="text-sm text-muted-foreground">
                                    {alert.message}
                                </p>
                            )}
                            <p className="flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                                {showSubject && alert.server && (
                                    <Link
                                        href={showServer(alert.server.id)}
                                        className="hover:underline"
                                    >
                                        {alert.server.name}
                                    </Link>
                                )}
                                {showSubject && alert.site && (
                                    <Link
                                        href={showSite(alert.site.id)}
                                        className="hover:underline"
                                    >
                                        {alert.site.domain}
                                    </Link>
                                )}
                                <span>
                                    {resolved
                                        ? `Lasted ${duration(alert.opened_at, alert.resolved_at)}, resolved ${timeAgo(alert.resolved_at)}`
                                        : `Since ${timeAgo(alert.opened_at)}`}
                                </span>
                            </p>
                        </div>
                    </li>
                );
            })}
        </ul>
    );
}

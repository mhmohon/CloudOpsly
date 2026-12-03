import { Link } from '@inertiajs/react';
import {
    AlertOctagon,
    AlertTriangle,
    ArrowRight,
    CheckCircle2,
} from 'lucide-react';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { duration, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { show as showServer } from '@/routes/servers';
import { show as showSite } from '@/routes/sites';
import type { AlertSummary } from '@/types';

/**
 * Alerts from the monitor, each with what it is about and since when. On its own it sits
 * in a card; `flat` leaves the card out, for use inside a Panel.
 */
export function AlertList({
    alerts,
    showSubject = true,
    flat = false,
}: Readonly<{
    alerts: AlertSummary[];
    showSubject?: boolean;
    flat?: boolean;
}>) {
    const list = (
        <ul className="row-list">
            {alerts.map((alert) => {
                const resolved = alert.resolved_at !== null;
                const Icon = resolved
                    ? CheckCircle2
                    : alert.severity === 'critical'
                      ? AlertOctagon
                      : AlertTriangle;
                const label = resolved
                    ? 'Resolved'
                    : alert.severity === 'critical'
                      ? 'Critical'
                      : 'Warning';
                const subject = alert.site
                    ? {
                          href: showSite(alert.site.id),
                          name: alert.site.domain,
                      }
                    : alert.server
                      ? {
                            href: showServer(alert.server.id),
                            name: alert.server.name,
                        }
                      : null;

                return (
                    <li key={alert.id} className="items-start!">
                        <span
                            className={cn(
                                'mt-0.5 grid size-9 shrink-0 place-items-center rounded-[10px]',
                                resolved
                                    ? 'bg-ok-tint text-ok'
                                    : alert.severity === 'critical'
                                      ? 'bg-err-tint text-err'
                                      : 'bg-warn-tint text-warn',
                            )}
                        >
                            <Icon className="size-4" aria-hidden />
                        </span>
                        <div className="grid min-w-0 flex-1 gap-0.5 leading-[1.35]">
                            <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[14px] font-semibold">
                                {alert.title}
                                <Tag
                                    tone={
                                        resolved
                                            ? 'muted'
                                            : alert.severity === 'critical'
                                              ? 'bad'
                                              : 'warn'
                                    }
                                >
                                    {label}
                                </Tag>
                            </p>
                            {!resolved && (
                                <p className="text-[13px] text-muted-foreground">
                                    {alert.message}
                                </p>
                            )}
                            <p className="flex flex-wrap gap-x-3 text-[12px] text-muted-foreground">
                                {showSubject && alert.server && (
                                    <Link
                                        href={showServer(alert.server.id)}
                                        className="font-semibold text-secondary-foreground hover:text-lime-text"
                                    >
                                        {alert.server.name}
                                    </Link>
                                )}
                                {showSubject && alert.site && (
                                    <Link
                                        href={showSite(alert.site.id)}
                                        className="font-semibold text-secondary-foreground hover:text-lime-text"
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
                        {showSubject && subject && (
                            <Button
                                asChild
                                variant="ghost"
                                size="icon-sm"
                                className="mt-0.5 shrink-0"
                            >
                                <Link
                                    href={subject.href}
                                    aria-label={`Open ${subject.name}`}
                                >
                                    <ArrowRight aria-hidden />
                                </Link>
                            </Button>
                        )}
                    </li>
                );
            })}
        </ul>
    );

    if (flat) {
        return list;
    }

    return (
        <div className="rounded-xl border bg-card px-5 py-1 shadow-card">
            {list}
        </div>
    );
}

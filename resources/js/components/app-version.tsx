import { usePage } from '@inertiajs/react';
import { GitCommitHorizontal } from 'lucide-react';
import { timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';

export type AppVersionInfo = {
    commit: string | null;
    short: string | null;
    date: string | null;
    subject: string | null;
    url: string | null;
    build: { commit: string; short: string; dirty: boolean } | null;
    stale: boolean;
};

/**
 * The commit the panel runs, at the foot of the sidebar. Links to it on GitHub.
 */
export function AppVersion() {
    const { appVersion } = usePage().props;

    if (!appVersion?.short) {
        return null;
    }

    const title = [
        appVersion.subject,
        appVersion.date && new Date(appVersion.date).toLocaleString(),
        appVersion.build &&
            `Pages built from ${appVersion.build.short}${appVersion.build.dirty ? ' with uncommitted changes' : ''}`,
    ]
        .filter(Boolean)
        .join('\n');

    const content = (
        <>
            <GitCommitHorizontal className="size-3.5 shrink-0" aria-hidden />
            <span className="font-mono">{appVersion.short}</span>
            {appVersion.date && (
                <span className="truncate">· {timeAgo(appVersion.date)}</span>
            )}
            {appVersion.stale && (
                <span className="ml-auto shrink-0 rounded bg-amber-500/15 px-1.5 text-[10px] text-amber-800 dark:text-amber-300">
                    old build
                </span>
            )}
        </>
    );
    const className = cn(
        'flex min-w-0 items-center gap-1.5 px-2 py-1 text-xs text-muted-foreground group-data-[collapsible=icon]:hidden',
        appVersion.url && 'hover:text-foreground',
    );

    return appVersion.url ? (
        <a
            href={appVersion.url}
            target="_blank"
            rel="noopener noreferrer"
            className={className}
            title={title}
            aria-label={`Version ${appVersion.short}`}
        >
            {content}
        </a>
    ) : (
        <p className={className} title={title}>
            {content}
        </p>
    );
}

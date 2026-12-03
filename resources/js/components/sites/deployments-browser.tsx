import { Link, router } from '@inertiajs/react';
import {
    ArrowUpRight,
    Check,
    Copy,
    GitBranch,
    GitCommitHorizontal,
    History,
    RefreshCw,
    RotateCcw,
    Search,
    SquareArrowOutUpRight,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { EmptyState } from '@/components/kit/empty-state';
import { FilterChips } from '@/components/kit/filter-chips';
import { Tag } from '@/components/kit/tag';
import type { TagTone } from '@/components/kit/tag';
import { LogViewer } from '@/components/log-viewer';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useClipboard } from '@/hooks/use-clipboard';
import { duration, timeAgo } from '@/lib/format';
import { requestJson } from '@/lib/json';
import { cn } from '@/lib/utils';
import { rollback } from '@/routes/sites';
import { log as taskLog, show as showTask } from '@/routes/tasks';
import type { DeploymentItem, SiteDetail, TaskDetail } from '@/types';
import { isFinished } from '@/types/tasks';

type Filter = 'all' | 'succeeded' | 'failed' | 'running';

const triggerLabels: Record<DeploymentItem['trigger'], string> = {
    create: 'First deploy',
    manual: 'Deploy button',
    push: 'Push to deploy',
    rollback: 'Rollback',
    hook: 'Deploy hook',
};

const isBusy = (d: DeploymentItem) =>
    d.status === 'running' || d.status === 'queued' || d.status === 'waiting';

const dotTone: Record<DeploymentItem['status'], string> = {
    succeeded: 'bg-ok',
    failed: 'bg-err',
    running: 'bg-info animate-pulse',
    queued: 'bg-muted-foreground/60',
    waiting: 'bg-info/70 animate-pulse',
    skipped: 'bg-muted-foreground/40',
};

const statusWord: Record<DeploymentItem['status'], string> = {
    succeeded: 'Deployed',
    failed: 'Failed',
    running: 'Deploying',
    queued: 'Queued',
    waiting: 'Waiting for checks',
    skipped: 'Not deployed',
};

function shortSha(sha: string | null): string | null {
    return sha ? sha.slice(0, 7) : null;
}

function title(d: DeploymentItem, site: SiteDetail): string {
    if (d.commit_message) {
        return d.commit_message.split('\n')[0];
    }

    return d.trigger === 'rollback'
        ? 'Rollback'
        : `Latest commit on ${site.branch ?? 'the branch'}`;
}

function seconds(d: DeploymentItem): number | null {
    if (!d.started_at || !d.finished_at) {
        return null;
    }

    return (
        (new Date(d.finished_at).getTime() - new Date(d.started_at).getTime()) /
        1000
    );
}

function formatSeconds(total: number): string {
    const s = Math.round(total);
    const m = Math.floor(s / 60);

    return m > 0 ? `${m}m ${s % 60}s` : `${s}s`;
}

function dayLabel(iso: string | null): string {
    if (!iso) {
        return 'Earlier';
    }

    const date = new Date(iso);
    const today = new Date();
    const start = (d: Date) =>
        new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime();
    const days = Math.round((start(today) - start(date)) / 86_400_000);

    if (days === 0) {
        return 'Today';
    }

    if (days === 1) {
        return 'Yesterday';
    }

    return date.toLocaleDateString(undefined, {
        weekday: days < 7 ? 'long' : undefined,
        month: 'short',
        day: 'numeric',
        year:
            date.getFullYear() === today.getFullYear() ? undefined : 'numeric',
    });
}

/**
 * A site's deployments, laid out like a CI dashboard: how deploys have gone lately on
 * top, the list on the left, and the chosen deployment's log on the right.
 */
export function DeploymentsBrowser({
    site,
    deployments,
    total,
    activeDeployment,
    selectedId,
    onSelect,
}: Readonly<{
    site: SiteDetail;
    deployments: DeploymentItem[];
    total: number;
    activeDeployment: TaskDetail | null;
    selectedId: number | null;
    onSelect: (id: number) => void;
}>) {
    const [filter, setFilter] = useState<Filter>('all');
    const [query, setQuery] = useState('');
    const detail = useRef<HTMLDivElement>(null);

    const selected =
        deployments.find((d) => d.id === selectedId) ??
        deployments.find(isBusy) ??
        deployments[0] ??
        null;

    const choose = (id: number) => {
        onSelect(id);

        // On a narrow screen the log sits under the list: bring it into view.
        if (!window.matchMedia('(min-width: 1280px)').matches) {
            requestAnimationFrame(() =>
                detail.current?.scrollIntoView({
                    behavior: 'smooth',
                    block: 'start',
                }),
            );
        }
    };

    if (deployments.length === 0) {
        return (
            <EmptyState icon={History} title="No deployments yet.">
                Deploy the site, or push to{' '}
                <span className="font-mono">{site.branch}</span> with push to
                deploy on, and each deploy shows up here with its log.
            </EmptyState>
        );
    }

    return (
        <div className="flex flex-col gap-4">
            <Summary
                site={site}
                deployments={deployments}
                selected={selected}
                onSelect={choose}
            />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-[minmax(340px,400px)_minmax(0,1fr)]">
                <DeploymentList
                    site={site}
                    deployments={deployments}
                    total={total}
                    selected={selected}
                    onSelect={choose}
                    filter={filter}
                    onFilter={setFilter}
                    query={query}
                    onQuery={setQuery}
                />
                <div ref={detail} className="min-w-0 scroll-mt-4">
                    {selected && (
                        <DeploymentDetail
                            key={selected.id}
                            site={site}
                            deployment={selected}
                            live={
                                activeDeployment?.id === selected.task_id
                                    ? activeDeployment
                                    : null
                            }
                        />
                    )}
                </div>
            </div>
        </div>
    );
}

/* Summary ------------------------------------------------------------------ */

function Summary({
    site,
    deployments,
    selected,
    onSelect,
}: Readonly<{
    site: SiteDetail;
    deployments: DeploymentItem[];
    selected: DeploymentItem | null;
    onSelect: (id: number) => void;
}>) {
    const [refreshing, setRefreshing] = useState(false);
    const [copied, copy] = useClipboard();
    const recent = deployments.slice(0, 20);
    const live = deployments.find((d) => d.live) ?? null;
    const running = deployments.find(isBusy) ?? null;
    const finished = recent.filter(
        (d) => d.status === 'succeeded' || d.status === 'failed',
    );
    const succeeded = finished.filter((d) => d.status === 'succeeded').length;
    const builds = recent
        .filter((d) => d.status === 'succeeded')
        .map(seconds)
        .filter((s): s is number => s !== null)
        .sort((a, b) => a - b);
    const typical =
        builds.length > 0 ? builds[Math.floor(builds.length / 2)] : null;
    const headline = running ?? live;
    const sha = shortSha(headline?.commit_sha ?? null);

    return (
        <section
            data-animate
            aria-label="Deployment summary"
            className="rounded-xl border bg-card p-5 shadow-card"
        >
            <div className="flex flex-wrap items-start gap-x-4 gap-y-3">
                <span
                    aria-hidden
                    className={cn(
                        'relative mt-1 grid size-5 shrink-0 place-items-center rounded-full',
                        running
                            ? 'bg-info-tint'
                            : live
                              ? 'bg-ok-tint'
                              : 'bg-wash',
                    )}
                >
                    <i
                        className={cn(
                            'size-2 rounded-full',
                            running
                                ? 'animate-pulse bg-info'
                                : live
                                  ? 'bg-ok'
                                  : 'bg-muted-foreground',
                        )}
                    />
                </span>
                <div className="min-w-0 flex-1">
                    <p className="text-[12.5px] text-muted-foreground">
                        {running ? (
                            <>
                                <span className="font-semibold text-info">
                                    {statusWord[running.status]}
                                </span>{' '}
                                · started {timeAgo(running.created_at)}
                            </>
                        ) : live ? (
                            <>
                                <span className="font-semibold text-ok">
                                    Live
                                </span>{' '}
                                · deployed{' '}
                                {timeAgo(live.finished_at ?? live.created_at)}
                            </>
                        ) : (
                            'No deployment is live yet'
                        )}
                    </p>
                    {headline && (
                        <div className="mt-1.5 flex min-w-0 flex-wrap items-center gap-2.5">
                            {sha && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        copy(headline.commit_sha ?? '')
                                    }
                                    aria-label={`Copy commit ${sha}`}
                                    className="inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-[8px] bg-secondary px-2 font-mono text-[12px] shadow-[inset_0_0_0_1px_var(--border)] transition-colors hover:bg-wash focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    {copied ? (
                                        <Check
                                            aria-hidden
                                            className="size-3.5 text-ok"
                                        />
                                    ) : (
                                        <Copy
                                            aria-hidden
                                            className="size-3.5 text-muted-foreground"
                                        />
                                    )}
                                    {sha}
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => onSelect(headline.id)}
                                className="min-w-0 cursor-pointer truncate text-left text-[15px] font-semibold tracking-[-0.005em] hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                {title(headline, site)}
                            </button>
                        </div>
                    )}
                </div>
            </div>

            <dl className="mt-5 grid grid-cols-2 gap-x-6 gap-y-4 md:grid-cols-[minmax(0,1.6fr)_repeat(3,minmax(0,1fr))_auto] md:items-end">
                <div className="col-span-2 md:col-span-1">
                    <dt className="text-[12px] text-muted-foreground">
                        Last {recent.length}{' '}
                        {recent.length === 1 ? 'deployment' : 'deployments'}
                    </dt>
                    <dd className="mt-2">
                        <ol
                            className="flex h-6 items-end gap-[3px]"
                            aria-label="Recent deployments, oldest first"
                        >
                            {[...recent].reverse().map((d) => (
                                <li key={d.id} className="h-full">
                                    <button
                                        type="button"
                                        onClick={() => onSelect(d.id)}
                                        title={`${statusWord[d.status]} · ${title(d, site)} · ${timeAgo(d.created_at)}`}
                                        aria-label={`${statusWord[d.status]}: ${title(d, site)}, ${timeAgo(d.created_at)}`}
                                        aria-current={selected?.id === d.id}
                                        className={cn(
                                            'block h-full w-2 cursor-pointer rounded-[3px] transition-[transform,opacity] duration-150 hover:scale-y-110 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:w-2.5',
                                            dotTone[d.status],
                                            selected?.id === d.id
                                                ? 'ring-2 ring-foreground/70 ring-offset-2 ring-offset-card'
                                                : 'opacity-85',
                                        )}
                                    />
                                </li>
                            ))}
                        </ol>
                    </dd>
                </div>
                <div>
                    <dt className="text-[12px] text-muted-foreground">
                        Succeeded
                    </dt>
                    <dd className="mt-1 text-[18px] font-semibold tabular-nums">
                        {succeeded}
                        <span className="text-muted-foreground">
                            {' '}
                            / {finished.length}
                        </span>
                    </dd>
                </div>
                <div>
                    <dt className="text-[12px] text-muted-foreground">
                        Typical build
                    </dt>
                    <dd className="mt-1 text-[18px] font-semibold tabular-nums">
                        {typical !== null ? formatSeconds(typical) : '—'}
                    </dd>
                </div>
                <div className="min-w-0">
                    <dt className="text-[12px] text-muted-foreground">
                        Repository
                    </dt>
                    <dd className="mt-1 truncate">
                        {site.repository ? (
                            <a
                                href={`https://github.com/${site.repository}`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex max-w-full items-center gap-1 font-mono text-[13px] font-semibold text-lime-text hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                <span className="truncate">
                                    {site.repository}
                                </span>
                                <ArrowUpRight
                                    aria-hidden
                                    className="size-3.5 shrink-0"
                                />
                            </a>
                        ) : (
                            '—'
                        )}
                    </dd>
                </div>
                <div className="col-span-2 md:col-span-1">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={refreshing}
                        onClick={() =>
                            router.reload({
                                only: [
                                    'deployments',
                                    'deploymentsTotal',
                                    'activeDeployment',
                                ],
                                onStart: () => setRefreshing(true),
                                onFinish: () => setRefreshing(false),
                            })
                        }
                    >
                        <RefreshCw
                            aria-hidden
                            className={cn(refreshing && 'animate-spin')}
                        />
                        Refresh
                    </Button>
                </div>
            </dl>
        </section>
    );
}

/* List --------------------------------------------------------------------- */

function DeploymentList({
    site,
    deployments,
    total,
    selected,
    onSelect,
    filter,
    onFilter,
    query,
    onQuery,
}: Readonly<{
    site: SiteDetail;
    deployments: DeploymentItem[];
    total: number;
    selected: DeploymentItem | null;
    onSelect: (id: number) => void;
    filter: Filter;
    onFilter: (f: Filter) => void;
    query: string;
    onQuery: (q: string) => void;
}>) {
    const search = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLDivElement>(null);
    const [loading, setLoading] = useState(false);

    // "/" jumps to the search box, as on GitHub.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement;

            if (
                e.key === '/' &&
                !e.metaKey &&
                !e.ctrlKey &&
                !['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) &&
                !target.isContentEditable
            ) {
                e.preventDefault();
                search.current?.focus();
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const counts = useMemo(
        () => ({
            all: deployments.length,
            succeeded: deployments.filter((d) => d.status === 'succeeded')
                .length,
            failed: deployments.filter((d) => d.status === 'failed').length,
            running: deployments.filter(isBusy).length,
        }),
        [deployments],
    );

    const needle = query.trim().toLowerCase();
    const shown = deployments.filter((d) => {
        const byStatus =
            filter === 'all' ||
            (filter === 'running' ? isBusy(d) : d.status === filter);
        const haystack = [
            d.commit_message,
            d.commit_sha,
            d.commit_author,
            d.user,
            triggerLabels[d.trigger],
            statusWord[d.status],
            site.branch,
        ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return byStatus && (needle === '' || haystack.includes(needle));
    });

    const groups: [string, DeploymentItem[]][] = [];
    for (const d of shown) {
        const label = dayLabel(d.created_at);
        const group = groups.at(-1);

        if (group && group[0] === label) {
            group[1].push(d);
        } else {
            groups.push([label, [d]]);
        }
    }

    // Arrow keys move through the list, like a file browser.
    const move = (from: number, by: number) => {
        const next = shown[from + by];

        if (next) {
            onSelect(next.id);
            list.current
                ?.querySelector<HTMLButtonElement>(
                    `[data-deployment="${next.id}"]`,
                )
                ?.focus();
        }
    };

    return (
        <section
            data-animate
            aria-label="Deployments"
            className="flex max-h-[70dvh] min-w-0 flex-col rounded-xl border bg-card shadow-card xl:sticky xl:top-4 xl:max-h-[calc(100dvh-2rem)]"
        >
            <div className="space-y-3 border-b px-4 pt-4 pb-3.5">
                <h2 className="flex items-baseline gap-2 text-[15px] font-semibold tracking-[-0.005em]">
                    Deployments
                    <span className="text-[12.5px] font-normal text-muted-foreground tabular-nums">
                        {total}
                    </span>
                </h2>
                <label className="relative flex items-center">
                    <span className="sr-only">Search deployments</span>
                    <Search
                        aria-hidden
                        className="pointer-events-none absolute left-3 size-4 text-muted-foreground"
                    />
                    <input
                        ref={search}
                        type="search"
                        value={query}
                        onChange={(e) => onQuery(e.target.value)}
                        onKeyDown={(e) => e.key === 'Escape' && onQuery('')}
                        placeholder="Search message, commit, author…"
                        className="h-9 w-full rounded-[10px] bg-secondary pr-9 pl-9 text-[13px] shadow-[inset_0_0_0_1px_var(--border)] outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    />
                    <kbd
                        aria-hidden
                        className="pointer-events-none absolute right-2.5 grid h-5 min-w-5 place-items-center rounded-[5px] bg-card px-1 font-mono text-[11px] text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]"
                    >
                        /
                    </kbd>
                </label>
                <FilterChips
                    label="Filter deployments by status"
                    value={filter}
                    onChange={onFilter}
                    options={[
                        { value: 'all', label: 'All', count: counts.all },
                        {
                            value: 'succeeded',
                            label: 'Successful',
                            count: counts.succeeded,
                        },
                        {
                            value: 'failed',
                            label: 'Failed',
                            count: counts.failed,
                        },
                        {
                            value: 'running',
                            label: 'Running',
                            count: counts.running,
                        },
                    ]}
                />
            </div>

            <div
                ref={list}
                className="min-h-0 flex-1 overflow-y-auto px-2 pb-2"
            >
                {shown.length === 0 ? (
                    <div className="px-3 py-10 text-center">
                        <p className="text-[13.5px] font-semibold">
                            No deployments match
                            {needle !== ''
                                ? ` “${query.trim()}”`
                                : ' this filter'}
                            .
                        </p>
                        <p className="mt-1 text-[12.5px] text-muted-foreground">
                            Try a commit hash or part of the message, or show
                            every status.
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="mt-3"
                            onClick={() => {
                                onQuery('');
                                onFilter('all');
                            }}
                        >
                            Clear filters
                        </Button>
                    </div>
                ) : (
                    groups.map(([label, items]) => (
                        <div key={label}>
                            <h3 className="sticky top-0 z-[1] bg-card px-2.5 pt-3.5 pb-1.5 text-[11px] font-semibold tracking-[0.06em] text-muted-foreground uppercase">
                                {label}
                            </h3>
                            <ul className="space-y-0.5">
                                {items.map((d) => {
                                    const on = selected?.id === d.id;
                                    const index = shown.indexOf(d);
                                    const took = seconds(d);

                                    return (
                                        <li key={d.id}>
                                            <button
                                                type="button"
                                                data-deployment={d.id}
                                                aria-current={
                                                    on ? 'true' : undefined
                                                }
                                                onClick={() => onSelect(d.id)}
                                                onKeyDown={(e) => {
                                                    if (e.key === 'ArrowDown') {
                                                        e.preventDefault();
                                                        move(index, 1);
                                                    } else if (
                                                        e.key === 'ArrowUp'
                                                    ) {
                                                        e.preventDefault();
                                                        move(index, -1);
                                                    }
                                                }}
                                                className={cn(
                                                    'group flex w-full cursor-pointer items-start gap-3 rounded-[10px] px-2.5 py-2.5 text-left transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                                    on
                                                        ? 'bg-wash shadow-[inset_0_0_0_1px_var(--border)]'
                                                        : 'hover:bg-wash/60',
                                                )}
                                            >
                                                <span
                                                    aria-hidden
                                                    className={cn(
                                                        'mt-[5px] size-2.5 shrink-0 rounded-full',
                                                        dotTone[d.status],
                                                    )}
                                                />
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex min-w-0 items-center gap-2">
                                                        <span
                                                            className={cn(
                                                                'truncate text-[13.5px] font-semibold',
                                                                d.status ===
                                                                    'failed' &&
                                                                    !d.commit_message &&
                                                                    'text-muted-foreground',
                                                            )}
                                                            title={title(
                                                                d,
                                                                site,
                                                            )}
                                                        >
                                                            {title(d, site)}
                                                        </span>
                                                        {d.live && (
                                                            <Tag
                                                                tone="lime"
                                                                className="h-[18px] px-1.5 text-[10.5px]"
                                                            >
                                                                LIVE
                                                            </Tag>
                                                        )}
                                                    </span>
                                                    <span className="mt-0.5 flex min-w-0 items-center gap-1.5 text-[12px] text-muted-foreground">
                                                        {d.commit_sha && (
                                                            <span className="font-mono text-foreground/80">
                                                                {shortSha(
                                                                    d.commit_sha,
                                                                )}
                                                            </span>
                                                        )}
                                                        {d.commit_sha && (
                                                            <span aria-hidden>
                                                                ·
                                                            </span>
                                                        )}
                                                        <span className="truncate">
                                                            {
                                                                triggerLabels[
                                                                    d.trigger
                                                                ]
                                                            }
                                                            {d.status !==
                                                                'succeeded' && (
                                                                <span
                                                                    className={cn(
                                                                        d.status ===
                                                                            'failed' &&
                                                                            'text-err',
                                                                    )}
                                                                >
                                                                    {' '}
                                                                    ·{' '}
                                                                    {
                                                                        statusWord[
                                                                            d
                                                                                .status
                                                                        ]
                                                                    }
                                                                </span>
                                                            )}
                                                        </span>
                                                    </span>
                                                </span>
                                                <span className="flex shrink-0 flex-col items-end gap-0.5 text-[11.5px] text-muted-foreground tabular-nums">
                                                    <span>
                                                        {timeAgo(d.created_at)}
                                                    </span>
                                                    <span className="font-mono">
                                                        {took !== null
                                                            ? formatSeconds(
                                                                  took,
                                                              )
                                                            : isBusy(d) &&
                                                                d.started_at
                                                              ? duration(
                                                                    d.started_at,
                                                                    null,
                                                                )
                                                              : '—'}
                                                    </span>
                                                </span>
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ))
                )}
            </div>

            <div className="flex min-h-12 items-center justify-between gap-3 border-t px-4 py-2 text-[12px] text-muted-foreground">
                <span className="tabular-nums">
                    Showing {deployments.length} of {total}
                </span>
                {deployments.length < total && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={loading}
                        onClick={() =>
                            router.reload({
                                only: ['deployments'],
                                data: { deployments: deployments.length + 20 },
                                onStart: () => setLoading(true),
                                onFinish: () => setLoading(false),
                            })
                        }
                    >
                        {loading ? 'Loading…' : 'Load more'}
                    </Button>
                )}
            </div>
        </section>
    );
}

/* Detail ------------------------------------------------------------------- */

const logCache = new Map<number, TaskDetail>();

function useTaskLog(
    taskId: number | null,
    live: TaskDetail | null,
    busy: boolean,
) {
    const [task, setTask] = useState<TaskDetail | null>(
        live ?? (taskId ? (logCache.get(taskId) ?? null) : null),
    );
    const [error, setError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (live) {
            setTask(live);

            return;
        }

        if (!taskId) {
            return;
        }

        let stopped = false;
        let timer: number | undefined;

        const load = async () => {
            try {
                const fresh = await requestJson<TaskDetail>(
                    taskLog(taskId).url,
                );

                if (stopped) {
                    return;
                }

                setTask(fresh);
                setError(null);

                if (isFinished(fresh.status)) {
                    logCache.set(taskId, fresh);
                } else {
                    timer = window.setTimeout(load, 2500);
                }
            } catch (e) {
                if (!stopped) {
                    setError(
                        e instanceof Error
                            ? e.message
                            : 'The log could not be loaded.',
                    );
                }
            }
        };

        if (!logCache.has(taskId) || busy) {
            void load();
        }

        return () => {
            stopped = true;
            window.clearTimeout(timer);
        };
    }, [taskId, live, busy, attempt]);

    return { task, error, retry: () => setAttempt((a) => a + 1) };
}

function DeploymentDetail({
    site,
    deployment: d,
    live,
}: Readonly<{
    site: SiteDetail;
    deployment: DeploymentItem;
    live: TaskDetail | null;
}>) {
    const [copied, copy] = useClipboard();
    const { task, error, retry } = useTaskLog(d.task_id, live, isBusy(d));
    const sha = shortSha(d.commit_sha);
    const took = seconds(d);
    const liveDeployment = d.live;

    const badge: { tone: TagTone; text: string; busy?: boolean } =
        d.status === 'succeeded'
            ? {
                  tone: 'ok',
                  text:
                      took !== null
                          ? `Deployed in ${formatSeconds(took)}`
                          : 'Deployed',
              }
            : d.status === 'failed'
              ? {
                    tone: 'bad',
                    text:
                        took !== null
                            ? `Failed after ${formatSeconds(took)}`
                            : 'Failed',
                }
              : d.status === 'running'
                ? {
                      tone: 'info',
                      text: `Deploying · ${duration(d.started_at, null)}`,
                      busy: true,
                  }
                : d.status === 'waiting'
                  ? { tone: 'info', text: 'Waiting for checks', busy: true }
                  : { tone: 'muted', text: statusWord[d.status] };

    return (
        <section
            data-animate
            aria-label="Deployment details"
            className="min-w-0 rounded-xl border bg-card shadow-card"
        >
            <header className="flex flex-wrap items-start justify-between gap-4 border-b px-5 pt-5 pb-4">
                <div className="min-w-0 flex-1 basis-72">
                    <div className="flex flex-wrap items-center gap-2 text-[12.5px] text-muted-foreground">
                        <Tag tone={badge.tone} busy={badge.busy}>
                            {badge.text}
                        </Tag>
                        {liveDeployment ? (
                            <span>Live now{sha ? `: ${sha}` : ''}</span>
                        ) : (
                            d.status === 'succeeded' && (
                                <span>Not the live release</span>
                            )
                        )}
                    </div>
                    <h2 className="mt-2.5 text-[18px] leading-snug font-semibold tracking-[-0.01em] text-balance break-words">
                        {title(d, site)}
                    </h2>
                    <p className="mt-2 flex flex-wrap items-center gap-x-3.5 gap-y-1 text-[12.5px] text-muted-foreground">
                        {sha && (
                            <span className="inline-flex items-center gap-1 font-mono text-foreground/85">
                                <GitCommitHorizontal
                                    aria-hidden
                                    className="size-3.5"
                                />
                                {sha}
                            </span>
                        )}
                        {site.branch && (
                            <span className="inline-flex items-center gap-1 font-mono">
                                <GitBranch aria-hidden className="size-3.5" />
                                {site.branch}
                            </span>
                        )}
                        <span>
                            {triggerLabels[d.trigger]}
                            {d.user
                                ? ` by ${d.user}`
                                : d.commit_author
                                  ? ` · ${d.commit_author}`
                                  : ''}
                        </span>
                        <time
                            dateTime={d.created_at ?? undefined}
                            title={
                                d.created_at
                                    ? new Date(d.created_at).toLocaleString()
                                    : undefined
                            }
                        >
                            {timeAgo(d.created_at)}
                        </time>
                    </p>
                    {d.note && (
                        <p className="mt-2 text-[12.5px] text-muted-foreground">
                            {d.note}
                        </p>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {d.commit_sha && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => copy(d.commit_sha ?? '')}
                        >
                            {copied ? (
                                <Check aria-hidden />
                            ) : (
                                <Copy aria-hidden />
                            )}
                            {copied ? 'Copied' : 'Copy commit'}
                        </Button>
                    )}
                    {d.commit_sha && site.repository && (
                        <Button asChild variant="outline" size="sm">
                            <a
                                href={`https://github.com/${site.repository}/commit/${d.commit_sha}`}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <ArrowUpRight aria-hidden />
                                View commit
                            </a>
                        </Button>
                    )}
                    {d.can_rollback && (
                        <RollbackButton site={site} deployment={d} />
                    )}
                    {d.task_id && (
                        <Button asChild variant="ghost" size="sm">
                            <Link
                                href={showTask(d.task_id)}
                                aria-label="Open the full task page"
                            >
                                <SquareArrowOutUpRight aria-hidden />
                                Task
                            </Link>
                        </Button>
                    )}
                </div>
            </header>

            <div className="p-5">
                {!d.task_id ? (
                    <p className="text-[13px] text-muted-foreground">
                        {d.status === 'waiting'
                            ? 'This deploy starts once GitHub checks on the commit pass.'
                            : 'Nothing ran for this deployment, so it has no log.'}
                    </p>
                ) : error && !task ? (
                    <div
                        role="alert"
                        className="rounded-[12px] bg-err-tint px-4 py-3 text-[13px] text-err"
                    >
                        {error}{' '}
                        <button
                            type="button"
                            onClick={retry}
                            className="cursor-pointer font-semibold underline underline-offset-2"
                        >
                            Try again
                        </button>
                    </div>
                ) : task ? (
                    <LogViewer
                        task={task}
                        fileName={`deploy-${site.domain}-${sha ?? d.id}`}
                    />
                ) : (
                    <div
                        className="space-y-3"
                        aria-busy="true"
                        aria-label="Loading the log"
                    >
                        <div className="flex gap-2">
                            <Skeleton className="h-7 w-48" />
                            <Skeleton className="ml-auto h-8 w-52" />
                        </div>
                        <Skeleton className="h-11 w-full" />
                        <Skeleton className="h-11 w-full" />
                        <Skeleton className="h-11 w-full" />
                    </div>
                )}
            </div>
        </section>
    );
}

function RollbackButton({
    site,
    deployment: d,
}: Readonly<{ site: SiteDetail; deployment: DeploymentItem }>) {
    const [processing, setProcessing] = useState(false);
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    <RotateCcw aria-hidden />
                    Roll back
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        Roll back to {shortSha(d.commit_sha) ?? 'this release'}?
                    </DialogTitle>
                    <DialogDescription>
                        {site.domain} switches back to this release at once.
                        Nothing is rebuilt, and database changes made since are
                        not undone.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline">Cancel</Button>
                    </DialogClose>
                    <Button
                        disabled={processing}
                        onClick={() =>
                            router.post(
                                rollback({ site: site.id, deployment: d.id })
                                    .url,
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setProcessing(true),
                                    onFinish: () => {
                                        setProcessing(false);
                                        setOpen(false);
                                    },
                                },
                            )
                        }
                    >
                        <RotateCcw aria-hidden />
                        Roll back
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

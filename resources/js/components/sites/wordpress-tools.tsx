import { Link, router } from '@inertiajs/react';
import {
    AlertOctagon,
    AlertTriangle,
    ArrowUpCircle,
    Bug,
    Database,
    Eraser,
    FileCheck2,
    HeartPulse,
    Info,
    KeyRound,
    LifeBuoy,
    PlugZap,
    Power,
    PowerOff,
    RefreshCw,
    ShieldCheck,
    Sparkles,
    Wrench,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { LogViewer } from '@/components/log-viewer';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { timeAgo } from '@/lib/format';
import { requestJson } from '@/lib/json';
import { cn } from '@/lib/utils';
import {
    fix as runFix,
    plugins as pluginAction,
    status as wordpressStatus,
} from '@/routes/sites/wordpress';
import { show as showTask } from '@/routes/tasks';
import type { SiteDetail, TaskDetail, TaskSummary } from '@/types';
import { isFinished } from '@/types/tasks';

export type WordPressFixInfo = {
    key: string;
    label: string;
    description: string;
    confirm: boolean;
    group: 'repair' | 'troubleshoot' | 'update';
};

type Package = {
    name: string;
    title: string;
    status: string;
    version: string;
    update: boolean;
    update_version: string | null;
};

type Issue = {
    id: string;
    severity: 'critical' | 'warning' | 'info';
    title: string;
    detail: string;
    fix: string | null;
    plugin: string | null;
};

type WordPressState = {
    installed: boolean;
    version: string | null;
    core_update: string | null;
    plugins: Package[];
    themes: Package[];
    debug: boolean;
    maintenance: boolean;
    foreign_files: number;
    safe_mode_plugins: string[] | null;
    http_status: number;
    object_cache: boolean;
    checked_at: string;
    issues: Issue[];
};

/** What a run would do, shown before it starts when it can change the site. */
type Plan = { title: string; fixes: string[]; deactivate: string[] };

const REPAIR_KIT = [
    'maintenance',
    'permissions',
    'cache',
    'database',
    'core-files',
];

const fixIcons: Record<string, LucideIcon> = {
    'health-check': HeartPulse,
    maintenance: Power,
    permissions: KeyRound,
    cache: Eraser,
    database: Database,
    'core-files': FileCheck2,
    'safe-mode': LifeBuoy,
    'restore-plugins': PlugZap,
    'debug-on': Bug,
    'debug-off': Bug,
    'update-core': ArrowUpCircle,
    'update-plugins': ArrowUpCircle,
    'update-themes': ArrowUpCircle,
};

const severity = {
    critical: {
        icon: AlertOctagon,
        label: 'Critical',
        className: 'bg-err-tint text-err',
    },
    warning: {
        icon: AlertTriangle,
        label: 'Warning',
        className: 'bg-warn-tint text-warn',
    },
    info: { icon: Info, label: 'Notice', className: 'bg-info-tint text-info' },
} as const;

const groups: [WordPressFixInfo['group'], string, string][] = [
    [
        'repair',
        'Repair',
        'Safe on a working site. Each one only changes what is broken.',
    ],
    [
        'troubleshoot',
        'Troubleshoot',
        'For a blank page, a 500 error, or to find what is wrong.',
    ],
    [
        'update',
        'Update',
        'The database is backed up first, to ~/.panel-wp-backups.',
    ],
];

/**
 * A WordPress site's health and the one-click fixes for it. The state is read live over
 * SSH, so it loads after the page and again whenever a fix finishes.
 */
export function WordPressTools({
    site,
    fixes,
    tasks,
    latest,
}: Readonly<{
    site: SiteDetail;
    fixes: WordPressFixInfo[];
    tasks: TaskSummary[];
    latest: TaskDetail | null;
}>) {
    const [state, setState] = useState<WordPressState | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [checking, setChecking] = useState(false);
    const [plan, setPlan] = useState<Plan | null>(null);
    const [sending, setSending] = useState(false);
    const running = latest !== null && !isFinished(latest.status);
    const lastStatus = useRef(latest?.status);

    const check = useCallback(async () => {
        setChecking(true);

        try {
            setState(
                await requestJson<WordPressState>(wordpressStatus(site.id).url),
            );
            setError(null);
        } catch (e) {
            setError(
                e instanceof Error
                    ? e.message
                    : 'The site could not be checked.',
            );
        } finally {
            setChecking(false);
        }
    }, [site.id]);

    useEffect(() => {
        void check();
    }, [check]);

    // Look at the site again as soon as a fix finishes, so the issues reflect it.
    useEffect(() => {
        const was = lastStatus.current;
        lastStatus.current = latest?.status;

        if (was && !isFinished(was) && latest && isFinished(latest.status)) {
            void check();
        }
    }, [latest, check]);

    const start = (next: Plan) => {
        router.post(
            runFix(site.id).url,
            { fixes: next.fixes, deactivate: next.deactivate },
            {
                preserveScroll: true,
                onStart: () => setSending(true),
                onFinish: () => {
                    setSending(false);
                    setPlan(null);
                },
            },
        );
    };

    const request = (next: Plan, confirm: boolean) =>
        confirm ? setPlan(next) : start(next);

    const byKey = Object.fromEntries(fixes.map((f) => [f.key, f]));
    const fixable = (state?.issues ?? []).filter(
        (i) => i.fix !== null || i.plugin !== null,
    );
    const fixAll: Plan = {
        title: `Fix ${fixable.length} ${fixable.length === 1 ? 'problem' : 'problems'}`,
        fixes: [
            ...new Set(
                fixable
                    .map((i) => i.fix)
                    .filter((f): f is string => f !== null),
            ),
        ],
        deactivate: [
            ...new Set(
                fixable
                    .map((i) => i.plugin)
                    .filter((p): p is string => p !== null),
            ),
        ],
    };
    const disabled = running || sending;

    return (
        <div className="flex flex-col gap-4">
            <Health
                site={site}
                state={state}
                error={error}
                checking={checking}
                running={running}
                disabled={disabled}
                fixAll={fixable.length > 0 ? fixAll : null}
                byKey={byKey}
                onCheck={check}
                onPlan={(next, confirm) => request(next, confirm)}
            />

            {(latest || tasks.length > 0) && (
                <Panel
                    title={
                        <>
                            {running ? 'Fixing now' : 'Last run'}
                            {latest && (
                                <TaskStatusBadge status={latest.status} />
                            )}
                        </>
                    }
                    description={
                        latest
                            ? `${latest.name.replace(/ on \S+$/, '')} · ${timeAgo(latest.started_at ?? latest.created_at)}`
                            : undefined
                    }
                    action={
                        latest && (
                            <Button asChild variant="ghost" size="sm">
                                <Link href={showTask(latest.id)}>
                                    Open task
                                </Link>
                            </Button>
                        )
                    }
                >
                    {latest && (
                        <LogViewer
                            task={latest}
                            fileName={`wordpress-${site.domain}-${latest.id}`}
                        />
                    )}
                    {tasks.length > 1 && (
                        <details className="group mt-4">
                            <summary className="cursor-pointer text-[12.5px] font-semibold text-muted-foreground hover:text-foreground">
                                Earlier runs ({tasks.length - 1})
                            </summary>
                            <ul className="row-list mt-2 text-[13px]">
                                {tasks.slice(1).map((t) => (
                                    <li key={t.id} className="justify-between">
                                        <Link
                                            href={showTask(t.id)}
                                            className="min-w-0 truncate font-semibold hover:underline"
                                        >
                                            {t.name.replace(/ on \S+$/, '')}
                                        </Link>
                                        <span className="flex shrink-0 items-center gap-3 text-[12px] text-muted-foreground">
                                            {timeAgo(
                                                t.started_at ?? t.created_at,
                                            )}
                                            <TaskStatusBadge
                                                status={t.status}
                                            />
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}
                </Panel>
            )}

            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="One-click fixes"
                    description="Each runs on the server as the site user and ends by checking the home page."
                    className="xl:col-span-7"
                    action={
                        <Button
                            type="button"
                            size="sm"
                            disabled={disabled}
                            onClick={() =>
                                request(
                                    {
                                        title: 'Run the repair kit',
                                        fixes: REPAIR_KIT,
                                        deactivate: [],
                                    },
                                    true,
                                )
                            }
                        >
                            <Wrench aria-hidden />
                            Run repair kit
                        </Button>
                    }
                >
                    <div className="space-y-5">
                        {groups.map(([group, heading, note]) => (
                            <div key={group}>
                                <h3 className="text-[12px] font-semibold tracking-[0.05em] text-muted-foreground uppercase">
                                    {heading}
                                </h3>
                                <p className="mt-0.5 text-[12px] text-muted-foreground">
                                    {note}
                                </p>
                                <ul className="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-2">
                                    {fixes
                                        .filter((f) => f.group === group)
                                        .filter(
                                            (f) =>
                                                !(
                                                    f.key === 'debug-on' &&
                                                    state?.debug
                                                ) &&
                                                !(
                                                    f.key === 'debug-off' &&
                                                    state &&
                                                    !state.debug
                                                ),
                                        )
                                        .filter(
                                            (f) =>
                                                f.key !== 'restore-plugins' ||
                                                state?.safe_mode_plugins,
                                        )
                                        .map((f) => {
                                            const Icon =
                                                fixIcons[f.key] ?? Wrench;

                                            return (
                                                <li key={f.key}>
                                                    <button
                                                        type="button"
                                                        disabled={disabled}
                                                        onClick={() =>
                                                            request(
                                                                {
                                                                    title: f.label,
                                                                    fixes: [
                                                                        f.key,
                                                                    ],
                                                                    deactivate:
                                                                        [],
                                                                },
                                                                f.confirm,
                                                            )
                                                        }
                                                        className="group flex h-full w-full cursor-pointer items-start gap-3 rounded-[12px] bg-secondary p-3 text-left shadow-[inset_0_0_0_1px_var(--border)] transition-[background-color,transform] duration-150 hover:bg-wash focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none active:scale-[0.99] disabled:cursor-not-allowed disabled:opacity-50"
                                                    >
                                                        <span className="grid size-8 shrink-0 place-items-center rounded-[9px] bg-lime-soft text-lime-text">
                                                            <Icon
                                                                aria-hidden
                                                                className="size-4"
                                                            />
                                                        </span>
                                                        <span className="min-w-0">
                                                            <span className="block text-[13.5px] font-semibold">
                                                                {f.label}
                                                            </span>
                                                            <span className="mt-0.5 block text-[12px] leading-snug text-muted-foreground">
                                                                {f.description}
                                                            </span>
                                                        </span>
                                                    </button>
                                                </li>
                                            );
                                        })}
                                </ul>
                            </div>
                        ))}
                    </div>
                </Panel>

                <Plugins
                    site={site}
                    state={state}
                    disabled={disabled}
                    className="xl:col-span-5"
                />
            </div>

            <Dialog
                open={plan !== null}
                onOpenChange={(open) => !open && setPlan(null)}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{plan?.title}?</DialogTitle>
                        <DialogDescription>
                            These run one after another on {site.domain}.
                            Progress shows on this tab.
                        </DialogDescription>
                    </DialogHeader>
                    <ol className="space-y-2 text-[13px]">
                        {plan?.deactivate.map((slug) => (
                            <li key={slug} className="flex gap-2.5">
                                <PowerOff
                                    aria-hidden
                                    className="mt-0.5 size-4 shrink-0 text-warn"
                                />
                                <span>
                                    <span className="font-semibold">
                                        Turn off {slug}
                                    </span>
                                    <span className="block text-[12px] text-muted-foreground">
                                        It caused a fatal error. Turn it back on
                                        from Plugins once it is fixed or
                                        updated.
                                    </span>
                                </span>
                            </li>
                        ))}
                        {plan?.fixes.some((k) =>
                            [
                                'update-core',
                                'update-plugins',
                                'update-themes',
                            ].includes(k),
                        ) && (
                            <li className="flex gap-2.5">
                                <Database
                                    aria-hidden
                                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                />
                                <span className="font-semibold">
                                    Back up the database
                                </span>
                            </li>
                        )}
                        {plan?.fixes.map((key) => {
                            const f = byKey[key];
                            const Icon = fixIcons[key] ?? Wrench;

                            return f ? (
                                <li key={key} className="flex gap-2.5">
                                    <Icon
                                        aria-hidden
                                        className="mt-0.5 size-4 shrink-0 text-lime-text"
                                    />
                                    <span>
                                        <span className="font-semibold">
                                            {f.label}
                                        </span>
                                        <span className="block text-[12px] text-muted-foreground">
                                            {f.description}
                                        </span>
                                    </span>
                                </li>
                            ) : null;
                        })}
                    </ol>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline">Cancel</Button>
                        </DialogClose>
                        <Button
                            disabled={sending}
                            onClick={() => plan && start(plan)}
                        >
                            {sending ? <Spinner /> : <Sparkles aria-hidden />}
                            Start
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/* Health ------------------------------------------------------------------- */

function Health({
    site,
    state,
    error,
    checking,
    running,
    disabled,
    fixAll,
    byKey,
    onCheck,
    onPlan,
}: Readonly<{
    site: SiteDetail;
    state: WordPressState | null;
    error: string | null;
    checking: boolean;
    running: boolean;
    disabled: boolean;
    fixAll: Plan | null;
    byKey: Record<string, WordPressFixInfo>;
    onCheck: () => void;
    onPlan: (plan: Plan, confirm: boolean) => void;
}>) {
    const issues = state?.issues ?? [];
    const critical = issues.some((i) => i.severity === 'critical');
    const problems = issues.filter((i) => i.severity !== 'info').length;

    const look = !state
        ? {
              icon: HeartPulse,
              tone: 'bg-wash text-muted-foreground',
              text: error ? 'Could not check the site' : 'Checking WordPress…',
          }
        : critical
          ? {
                icon: AlertOctagon,
                tone: 'bg-err-tint text-err',
                text: 'The site needs attention',
            }
          : problems > 0
            ? {
                  icon: AlertTriangle,
                  tone: 'bg-warn-tint text-warn',
                  text: `${problems} ${problems === 1 ? 'thing' : 'things'} to look at`,
              }
            : {
                  icon: ShieldCheck,
                  tone: 'bg-ok-tint text-ok',
                  text: 'WordPress is healthy',
              };
    const Icon = look.icon;

    const plugins = state?.plugins ?? [];
    const active = plugins.filter(
        (p) => p.status === 'active' || p.status === 'must-use',
    ).length;
    const pluginUpdates = plugins.filter((p) => p.update).length;

    return (
        <section
            data-animate
            aria-label="WordPress health"
            className="rounded-xl border bg-card shadow-card"
        >
            <div className="flex flex-wrap items-center gap-4 p-5">
                <span
                    className={cn(
                        'grid size-12 shrink-0 place-items-center rounded-[14px]',
                        look.tone,
                    )}
                >
                    {state || error ? (
                        <Icon aria-hidden className="size-6" />
                    ) : (
                        <Spinner />
                    )}
                </span>
                <div className="min-w-0 flex-1 basis-56">
                    <h2 className="text-[18px] font-semibold tracking-[-0.01em]">
                        {look.text}
                    </h2>
                    <p
                        className="mt-0.5 text-[12.5px] text-muted-foreground"
                        aria-live="polite"
                    >
                        {error
                            ? error
                            : state
                              ? `Checked ${timeAgo(state.checked_at)}${running ? ' · a fix is running' : ''}`
                              : `Reading ${site.domain} over SSH`}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={onCheck}
                        disabled={checking}
                    >
                        <RefreshCw
                            aria-hidden
                            className={cn(checking && 'animate-spin')}
                        />
                        Check again
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={disabled}
                        onClick={() =>
                            onPlan(
                                {
                                    title: 'Run a health check',
                                    fixes: ['health-check'],
                                    deactivate: [],
                                },
                                false,
                            )
                        }
                    >
                        <HeartPulse aria-hidden />
                        Deep health check
                    </Button>
                    {fixAll && (
                        <Button
                            type="button"
                            size="sm"
                            disabled={disabled}
                            onClick={() => onPlan(fixAll, true)}
                        >
                            <Sparkles aria-hidden />
                            Fix {fixAll.title.replace(/^Fix /, '')}{' '}
                            automatically
                        </Button>
                    )}
                </div>
            </div>

            <dl className="grid grid-cols-2 gap-px border-t bg-border sm:grid-cols-3 xl:grid-cols-5 [&>div]:bg-card [&>div]:px-5 [&>div]:py-3.5">
                <Fact label="WordPress" loading={!state && !error}>
                    {state?.version ?? '—'}
                    {state?.core_update && (
                        <Tag tone="warn" className="ml-2">
                            {state.core_update} available
                        </Tag>
                    )}
                </Fact>
                <Fact label="Plugins" loading={!state && !error}>
                    {state ? `${active} on · ${plugins.length} total` : '—'}
                    {pluginUpdates > 0 && (
                        <Tag tone="warn" className="ml-2">
                            {pluginUpdates} updates
                        </Tag>
                    )}
                </Fact>
                <Fact label="Home page" loading={!state && !error}>
                    {state ? (
                        <Tag
                            tone={
                                state.http_status >= 200 &&
                                state.http_status < 400
                                    ? 'ok'
                                    : 'bad'
                            }
                        >
                            {state.http_status === 0
                                ? 'No answer'
                                : `HTTP ${state.http_status}`}
                        </Tag>
                    ) : (
                        '—'
                    )}
                </Fact>
                <Fact label="Debug mode" loading={!state && !error}>
                    {state ? (state.debug ? 'On' : 'Off') : '—'}
                </Fact>
                <Fact label="Object cache" loading={!state && !error}>
                    {state ? (state.object_cache ? 'Redis' : 'None') : '—'}
                </Fact>
            </dl>

            {error && !state && (
                <div className="border-t px-5 py-4 text-[13px]">
                    <p className="text-muted-foreground">
                        The panel could not reach the server. The fixes below
                        still work: they run as tasks once the server answers.
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="mt-3"
                        onClick={onCheck}
                    >
                        Try again
                    </Button>
                </div>
            )}

            {issues.length > 0 && (
                <ul className="divide-y border-t">
                    {issues.map((issue) => {
                        const s = severity[issue.severity];
                        const SIcon = s.icon;
                        const fix = issue.fix ? byKey[issue.fix] : null;

                        return (
                            <li
                                key={issue.id}
                                className="flex flex-wrap items-start gap-3 px-5 py-3.5"
                            >
                                <span
                                    className={cn(
                                        'grid size-8 shrink-0 place-items-center rounded-[9px]',
                                        s.className,
                                    )}
                                >
                                    <SIcon aria-hidden className="size-4" />
                                </span>
                                <div className="min-w-0 flex-1 basis-60">
                                    <p className="flex flex-wrap items-center gap-2 text-[13.5px] font-semibold">
                                        <span className="sr-only">
                                            {s.label}:{' '}
                                        </span>
                                        {issue.title}
                                    </p>
                                    <p className="mt-0.5 text-[12.5px] break-words text-muted-foreground">
                                        {issue.detail}
                                    </p>
                                </div>
                                {issue.plugin ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        disabled={disabled}
                                        onClick={() =>
                                            onPlan(
                                                {
                                                    title: `Turn off ${issue.plugin}`,
                                                    fixes: ['cache'],
                                                    deactivate: [issue.plugin!],
                                                },
                                                true,
                                            )
                                        }
                                    >
                                        <PowerOff aria-hidden />
                                        Turn off {issue.plugin}
                                    </Button>
                                ) : (
                                    fix && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            disabled={disabled}
                                            onClick={() =>
                                                onPlan(
                                                    {
                                                        title: fix.label,
                                                        fixes: [fix.key],
                                                        deactivate: [],
                                                    },
                                                    fix.confirm,
                                                )
                                            }
                                        >
                                            <Wrench aria-hidden />
                                            {fix.label}
                                        </Button>
                                    )
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}

            {state && issues.length === 0 && (
                <p className="border-t px-5 py-3.5 text-[12.5px] text-muted-foreground">
                    No problems found: the home page answers, files belong to{' '}
                    {site.system_user}, and everything is up to date.
                </p>
            )}
        </section>
    );
}

function Fact({
    label,
    loading,
    children,
}: Readonly<{ label: string; loading: boolean; children: React.ReactNode }>) {
    return (
        <div className="min-w-0">
            <dt className="text-[12px] text-muted-foreground">{label}</dt>
            <dd className="mt-1 flex flex-wrap items-center text-[14px] font-semibold tabular-nums">
                {loading ? <Skeleton className="h-5 w-20" /> : children}
            </dd>
        </div>
    );
}

/* Plugins ------------------------------------------------------------------ */

function Plugins({
    site,
    state,
    disabled,
    className,
}: Readonly<{
    site: SiteDetail;
    state: WordPressState | null;
    disabled: boolean;
    className?: string;
}>) {
    const [busy, setBusy] = useState<string | null>(null);
    const plugins = [...(state?.plugins ?? [])].sort(
        (a, b) =>
            Number(b.update) - Number(a.update) ||
            a.title.localeCompare(b.title),
    );

    const act = (
        plugin: string,
        action: 'activate' | 'deactivate' | 'update',
    ) =>
        router.post(
            pluginAction(site.id).url,
            { plugin, action },
            {
                preserveScroll: true,
                onStart: () => setBusy(`${plugin}:${action}`),
                onFinish: () => setBusy(null),
            },
        );

    return (
        <Panel
            flush
            title="Plugins"
            description="Turned on and off without loading the others, so a broken plugin cannot get in the way."
            className={className}
        >
            {!state ? (
                <div className="space-y-2 px-5 pb-5">
                    <Skeleton className="h-12 w-full" />
                    <Skeleton className="h-12 w-full" />
                    <Skeleton className="h-12 w-full" />
                </div>
            ) : plugins.length === 0 ? (
                <p className="px-5 pb-5 text-[13px] text-muted-foreground">
                    No plugins are installed.
                </p>
            ) : (
                <ul className="row-list max-h-[520px] overflow-y-auto px-5 pb-1">
                    {plugins.map((p) => {
                        const on =
                            p.status === 'active' ||
                            p.status === 'active-network';
                        const mustUse =
                            p.status === 'must-use' || p.status === 'dropin';

                        return (
                            <li key={p.name} className="flex-wrap gap-y-2">
                                <div className="min-w-0 flex-1 basis-40">
                                    <p
                                        className="truncate text-[13.5px] font-semibold"
                                        title={p.title}
                                    >
                                        {p.title}
                                    </p>
                                    <p className="text-[12px] text-muted-foreground tabular-nums">
                                        <span className="font-mono">
                                            {p.name}
                                        </span>{' '}
                                        · {p.version}
                                        {p.update && p.update_version && (
                                            <span className="text-warn">
                                                {' '}
                                                → {p.update_version}
                                            </span>
                                        )}
                                    </p>
                                </div>
                                <Tag tone={on ? 'ok' : 'muted'}>
                                    {mustUse ? 'Must-use' : on ? 'On' : 'Off'}
                                </Tag>
                                {!mustUse && (
                                    <div className="flex shrink-0 gap-1">
                                        {p.update && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={
                                                    disabled || busy !== null
                                                }
                                                onClick={() =>
                                                    act(p.name, 'update')
                                                }
                                                aria-label={`Update ${p.title}`}
                                            >
                                                {busy === `${p.name}:update` ? (
                                                    <Spinner />
                                                ) : (
                                                    <ArrowUpCircle
                                                        aria-hidden
                                                    />
                                                )}
                                                Update
                                            </Button>
                                        )}
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            disabled={disabled || busy !== null}
                                            onClick={() =>
                                                act(
                                                    p.name,
                                                    on
                                                        ? 'deactivate'
                                                        : 'activate',
                                                )
                                            }
                                            aria-label={`${on ? 'Turn off' : 'Turn on'} ${p.title}`}
                                        >
                                            {on ? (
                                                <PowerOff aria-hidden />
                                            ) : (
                                                <Power aria-hidden />
                                            )}
                                            {on ? 'Turn off' : 'Turn on'}
                                        </Button>
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            {state && state.themes.length > 0 && (
                <PanelFoot>
                    Themes:{' '}
                    {state.themes
                        .filter((t) => t.status === 'active')
                        .map((t) => t.title)
                        .join(', ') || 'none active'}
                    {state.themes.some((t) => t.update) &&
                        ' · updates available'}
                </PanelFoot>
            )}
        </Panel>
    );
}

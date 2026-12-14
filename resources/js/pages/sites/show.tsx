import { Form, Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    AlertTriangle,
    Check,
    CircleAlert,
    Copy,
    ExternalLink,
    Eye,
    FileText,
    Globe,
    Lock,
    Plus,
    Rocket,
    RotateCcw,
    RotateCw,
    ShieldCheck,
    ShieldOff,
    Terminal,
    Trash2,
    X,
} from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { useIsAdmin } from '@/hooks/use-is-admin';
import {
    DeploymentStatusBadge,
    SiteStatusBadge,
} from '@/components/status-badges';
import { TaskOutput, TaskProgress } from '@/components/task-progress';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useClipboard } from '@/hooks/use-clipboard';
import { duration, timeAgo } from '@/lib/format';
import { requestJson } from '@/lib/json';
import { cn, firstError } from '@/lib/utils';
import {
    index as databasesIndex,
    show as showDatabase,
} from '@/routes/databases';
import { show as showServer } from '@/routes/servers';
import {
    autoDeployCheck,
    deploy,
    destroy,
    dnsCheck,
    domain as changeDomain,
    environment,
    index,
    scheduler,
    settings,
    setup,
    ssl,
} from '@/routes/sites';
import {
    destroy as destroyDaemon,
    store as storeDaemon,
} from '@/routes/sites/daemons';
import {
    destroy as destroyDeployHook,
    store as storeDeployHook,
} from '@/routes/sites/deploy-hook';
import { update as updateEnvironment } from '@/routes/sites/environment';
import { logs as siteLogs } from '@/routes/sites';
import { edit as editSshKeys } from '@/routes/ssh-keys';
import { run as runCommand } from '@/routes/sites/commands';
import { password as wordpressPassword } from '@/routes/sites/wordpress';
import {
    credentials as redisCredentials,
    destroy as removeRedis,
    password as resetRedisPassword,
    store as addRedis,
} from '@/routes/sites/redis';
import { show as showTask } from '@/routes/tasks';
import type {
    AutoDeployCheckResult,
    DaemonItem,
    DeploymentItem,
    SiteDetail,
    TaskDetail,
    TaskSummary,
} from '@/types';
import { isFinished } from '@/types/tasks';
import { useMagnetic } from '@/hooks/use-magnetic';
import { TabBar } from '@/components/tab-bar';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { Segmented } from '@/components/kit/segmented';
import { Tag } from '@/components/kit/tag';
import { sectionEntrance } from '@/lib/motion';
import { DeploymentsBrowser } from '@/components/sites/deployments-browser';
import { WordPressTools } from '@/components/sites/wordpress-tools';
import { DnsSummary, UpdateDnsButton } from '@/components/sites/site-dns';
import type { SiteDnsInfo } from '@/components/sites/site-dns';
import type { WordPressFixInfo } from '@/components/sites/wordpress-tools';

type Props = {
    site: SiteDetail;
    /** Deferred: arrives just after the page. */
    dns?: SiteDnsInfo;
    setup: TaskDetail | null;
    activeDeployment: TaskDetail | null;
    deployments: DeploymentItem[];
    deploymentsTotal: number;
    wordpressFixes: WordPressFixInfo[];
    wordpressTasks: TaskSummary[];
    wordpressTask: TaskDetail | null;
    database: {
        id: number;
        name: string;
        username: string;
        status: string;
        engine: string;
    } | null;
    redis: RedisDetails | null;
    redisAvailable: boolean;
    redisFirstOnServer: boolean;
    daemons: DaemonItem[];
    commands: CommandItem[];
    latestCommand: (TaskDetail & { command: string }) | null;
    recentTasks: TaskSummary[];
};

type CommandItem = TaskSummary & { command: string };

type RedisDetails = {
    username: string;
    prefix: string;
    database: number;
    cache_database: number;
    status: 'creating' | 'active' | 'failed' | 'removing';
};

const TABS = [
    'overview',
    'wordpress',
    'deployments',
    'settings',
    'environment',
    'processes',
    'commands',
    'logs',
] as const;

type Tab = (typeof TABS)[number];

export default function SiteShow(props: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const {
        site,
        setup: setupTask,
        activeDeployment,
        deployments,
        recentTasks,
    } = props;
    const [tab, setTab] = useState<Tab>(() => {
        const fromHash =
            typeof window === 'undefined' ? '' : window.location.hash.slice(1);

        const available: Record<Tab, boolean> = {
            overview: true,
            wordpress: site.type === 'wordpress',
            deployments: true,
            settings: true,
            environment: site.has_environment,
            processes: site.uses_releases,
            commands: true,
            logs: true,
        };

        return (TABS as readonly string[]).includes(fromHash) &&
            available[fromHash as Tab]
            ? (fromHash as Tab)
            : 'overview';
    });

    const openTab = setTab;

    // Keep the open tab in the address (#environment), so a reload or a shared link
    // opens it. A save redirects back without the hash, so put it back after each visit.
    useEffect(() => {
        const sync = () => {
            const hash = tab === 'overview' ? '' : `#${tab}`;

            if (window.location.hash !== hash) {
                window.history.replaceState(
                    window.history.state,
                    '',
                    `${window.location.pathname}${window.location.search}${hash}`,
                );
            }
        };

        sync();

        // A save on this page fires no "navigate", only "finish", after the address is written.
        return router.on('finish', sync);
    }, [tab]);
    const [selectedDeployment, setSelectedDeployment] = useState<number | null>(
        null,
    );
    const tabPanel = useRef<HTMLDivElement>(null);
    const shownTab = useRef(tab);

    // The page entrance brings in the first tab; a tab picked later comes in by itself.
    useLayoutEffect(() => {
        if (shownTab.current === tab || !tabPanel.current) {
            return;
        }

        shownTab.current = tab;

        return sectionEntrance(tabPanel.current);
    }, [tab]);

    const busy =
        site.status === 'creating' ||
        site.status === 'deleting' ||
        activeDeployment !== null ||
        deployments.some(
            (d) =>
                d.status === 'waiting' ||
                d.status === 'queued' ||
                d.status === 'running',
        ) ||
        recentTasks.some((t) => !isFinished(t.status)) ||
        site.ssl_status === 'pending';
    const { start, stop } = usePoll(2500, {}, { autoStart: false });

    useEffect(() => {
        if (busy) {
            start();
        } else {
            stop();
        }
    }, [busy, start, stop]);

    const tabs: [Tab, string, number?][] = [
        ['overview', 'Overview'],
        ...(site.type === 'wordpress'
            ? ([['wordpress', 'WordPress']] as [Tab, string][])
            : []),
        site.uses_releases
            ? ['deployments', 'Deployments', props.deploymentsTotal]
            : ['deployments', 'Activity', recentTasks.length],
        ['settings', 'Settings'],
        ...(site.has_environment
            ? ([['environment', 'Environment']] as [Tab, string][])
            : []),
        ...(site.uses_releases
            ? ([
                  [
                      'processes',
                      site.type === 'laravel'
                          ? 'Queues & scheduler'
                          : 'Background processes',
                      props.daemons.length,
                  ],
              ] as [Tab, string, number][])
            : []),
        ['commands', 'Commands', props.commands.length],
        ['logs', 'Logs'],
    ];

    return (
        <>
            <Head title={site.domain} />
            <div className="flex flex-1 flex-col gap-4">
                <Header site={site} />

                <Facts
                    site={site}
                    deployments={deployments}
                    database={props.database}
                />

                {setupTask && site.status !== 'active' && (
                    <SetupProgress site={site} task={setupTask} />
                )}

                {site.status === 'active' && (
                    <>
                        {activeDeployment && tab !== 'deployments' && (
                            <DeployingBanner
                                task={activeDeployment}
                                deployment={deployments.find(
                                    (d) => d.task_id === activeDeployment.id,
                                )}
                                onOpen={(id) => {
                                    setSelectedDeployment(id);
                                    openTab('deployments');
                                }}
                            />
                        )}

                        <TabBar
                            tabs={tabs}
                            value={tab}
                            onChange={openTab}
                            label="Site sections"
                        />

                        <div ref={tabPanel} className="contents">
                            {tab === 'overview' && <Overview {...props} />}
                            {tab === 'wordpress' && (
                                <WordPressTools
                                    site={site}
                                    fixes={props.wordpressFixes}
                                    tasks={props.wordpressTasks}
                                    latest={props.wordpressTask}
                                />
                            )}
                            {tab === 'deployments' && (
                                <Deployments
                                    site={site}
                                    deployments={deployments}
                                    total={props.deploymentsTotal}
                                    activeDeployment={activeDeployment}
                                    selectedId={selectedDeployment}
                                    onSelect={setSelectedDeployment}
                                    recentTasks={recentTasks}
                                />
                            )}
                            {tab === 'settings' && (
                                <div className="grid grid-cols-1 gap-4 xl:grid-cols-12">
                                    <Panel
                                        title="Settings"
                                        description="How the site is built and served."
                                        className="xl:col-span-8"
                                    >
                                        <Settings site={site} />
                                    </Panel>
                                    {site.repository && (
                                        <Panel
                                            title="Deploy hook"
                                            description="Deploy from CI or any other tool."
                                            className="h-fit xl:col-span-4"
                                        >
                                            <DeployHook site={site} />
                                        </Panel>
                                    )}
                                </div>
                            )}
                            {tab === 'environment' && (
                                <Panel title="Environment">
                                    <Environment site={site} />
                                </Panel>
                            )}
                            {tab === 'commands' && (
                                <Commands
                                    site={site}
                                    commands={props.commands}
                                    latest={props.latestCommand}
                                />
                            )}
                            {tab === 'logs' && <Logs site={site} />}
                            {tab === 'processes' && (
                                <Processes
                                    site={site}
                                    daemons={props.daemons}
                                />
                            )}
                        </div>
                    </>
                )}

                {isAdmin && (
                    <DeleteSite site={site} database={props.database} />
                )}
            </div>
        </>
    );
}

SiteShow.layout = {
    breadcrumbs: [{ title: 'Sites', href: index() }],
};

/* Header ------------------------------------------------------------------- */

function Header({ site }: Readonly<{ site: SiteDetail }>) {
    const deployButton = useMagnetic<HTMLButtonElement>();

    return (
        <PageHeader
            title={site.domain}
            className="mb-1"
            eyebrow={
                <span className="flex flex-wrap items-center gap-2">
                    <SiteStatusBadge status={site.status} />
                    {site.is_test_domain && <Tag tone="muted">Test domain</Tag>}
                </span>
            }
            description={
                <span className="flex flex-wrap gap-x-4 gap-y-1">
                    <span>
                        {site.type_label}
                        {site.php_version && ` · PHP ${site.php_version}`}
                        {site.node_version && ` · Node.js ${site.node_version}`}
                    </span>
                    {site.server && (
                        <Link
                            href={showServer(site.server.id)}
                            className="hover:text-foreground hover:underline"
                        >
                            {site.server.name}
                        </Link>
                    )}
                    {site.repository && (
                        <a
                            href={`https://github.com/${site.repository}`}
                            target="_blank"
                            rel="noreferrer"
                            className="font-mono text-[13px] hover:text-foreground hover:underline"
                        >
                            {site.repository}@{site.branch}
                        </a>
                    )}
                </span>
            }
            actions={
                <>
                    <Button asChild variant="outline">
                        <a href={site.url} target="_blank" rel="noreferrer">
                            <ExternalLink aria-hidden />
                            Visit
                        </a>
                    </Button>
                    {site.status === 'active' && site.is_test_domain && (
                        <ChangeDomain site={site} inHeader />
                    )}
                    {site.status === 'active' && site.repository && (
                        <Form
                            {...deploy.form(site.id)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    ref={deployButton}
                                    type="submit"
                                    disabled={processing}
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : (
                                        <Rocket aria-hidden />
                                    )}
                                    Deploy
                                </Button>
                            )}
                        </Form>
                    )}
                </>
            }
        />
    );
}

/**
 * How the site is doing right now, on sunken tiles under the title. The title line
 * already names the type, runtime, server and branch, so these show live state.
 */
function Facts({
    site,
    deployments,
    database,
}: Readonly<{
    site: SiteDetail;
    deployments: DeploymentItem[];
    database: Props['database'];
}>) {
    const last = deployments[0] ?? null;
    const okIcon = 'size-4 shrink-0 text-ok';
    const facts: { label: string; value: ReactNode; detail?: ReactNode }[] = [
        site.ssl_status === 'issued'
            ? {
                  label: 'HTTPS',
                  value: (
                      <>
                          <ShieldCheck className={okIcon} aria-hidden /> On
                      </>
                  ),
                  detail: site.ssl_expires_at
                      ? `Renews itself, valid until ${new Date(site.ssl_expires_at).toLocaleDateString()}`
                      : 'Renews itself',
              }
            : site.ssl_status === 'pending'
              ? {
                    label: 'HTTPS',
                    value: (
                        <>
                            <Spinner /> Issuing
                        </>
                    ),
                }
              : {
                    label: 'HTTPS',
                    value: (
                        <>
                            <ShieldOff
                                className={cn(
                                    'size-4 shrink-0',
                                    site.ssl_status === 'failed'
                                        ? 'text-err'
                                        : 'text-muted-foreground',
                                )}
                                aria-hidden
                            />
                            {site.ssl_status === 'failed' ? 'Failed' : 'Off'}
                        </>
                    ),
                    detail:
                        site.ssl_status === 'failed'
                            ? (site.ssl_error ?? 'See Overview to try again')
                            : 'Turn it on from Overview',
                },
        site.uptime === null
            ? {
                  label: 'Uptime',
                  value: 'Not checked',
                  detail: 'Every 5 minutes',
              }
            : site.uptime.status === 'up'
              ? {
                    label: 'Uptime',
                    value: (
                        <>
                            <Check className={okIcon} aria-hidden /> Up
                        </>
                    ),
                    detail: `${site.uptime.response_ms !== null ? `${site.uptime.response_ms} ms, ` : ''}${timeAgo(site.uptime.checked_at)}`,
                }
              : {
                    label: 'Uptime',
                    value: (
                        <>
                            <CircleAlert
                                className="size-4 shrink-0 text-err"
                                aria-hidden
                            />{' '}
                            Down
                        </>
                    ),
                    detail: site.uptime.error,
                },
        site.uses_releases
            ? {
                  label: 'Last deploy',
                  value: last ? timeAgo(last.created_at) : 'Not yet',
                  detail: last ? (
                      <DeploymentStatusBadge status={last.status} />
                  ) : undefined,
              }
            : {
                  label: 'Server',
                  value: site.server ? (
                      <Link
                          href={showServer(site.server.id)}
                          className="truncate hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                      >
                          {site.server.name}
                      </Link>
                  ) : (
                      '—'
                  ),
              },
        database
            ? {
                  label: 'Database',
                  value: (
                      <span className="truncate font-mono text-[14px]">
                          {database.name}
                      </span>
                  ),
                  detail:
                      database.status === 'active' ? (
                          <Link
                              href={showDatabase(database.id)}
                              className="font-semibold text-lime-text hover:underline"
                          >
                              Browse {database.engine}
                          </Link>
                      ) : (
                          database.engine
                      ),
              }
            : { label: 'Database', value: 'None' },
    ];

    return (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            {facts.map((fact) => (
                <div
                    key={fact.label}
                    data-animate
                    className="min-w-0 rounded-[14px] bg-secondary px-3.5 py-3 shadow-[inset_0_0_0_1px_var(--border)]"
                >
                    <div className="text-[12px] text-muted-foreground">
                        {fact.label}
                    </div>
                    <div className="mt-0.5 flex min-w-0 items-center gap-1.5 text-[16px] font-semibold tracking-[-0.01em]">
                        {fact.value}
                    </div>
                    {fact.detail && (
                        <div className="mt-0.5 truncate text-[12px] text-muted-foreground">
                            {fact.detail}
                        </div>
                    )}
                </div>
            ))}
        </div>
    );
}

function SetupProgress({
    site,
    task,
}: Readonly<{ site: SiteDetail; task: TaskDetail }>) {
    const failed = site.status === 'failed';

    return (
        <section className="space-y-4">
            {failed ? (
                <div
                    data-slot="card"
                    role="alert"
                    className="flex gap-3 rounded-xl border bg-card p-5 shadow-card"
                >
                    <span className="grid size-9 shrink-0 place-items-center rounded-[10px] bg-err-tint text-err">
                        <X className="size-4" aria-hidden />
                    </span>
                    <div className="min-w-0 flex-1 space-y-1.5 text-[13.5px]">
                        <h2 className="text-[15px] font-semibold">
                            Setup stopped
                        </h2>
                        <p className="text-err">{task.error}</p>
                        <p className="text-muted-foreground">
                            The reason is usually at the end of the output
                            below. Change what caused it here, then try again.
                            Finished steps pass quickly.
                        </p>
                        <div className="mt-3 flex flex-wrap gap-2">
                            {site.has_environment && (
                                <FixDialog
                                    label="Edit .env"
                                    icon={<FileText aria-hidden />}
                                    title="Environment"
                                    description="Add what the app needs to start, such as API keys. The saved file is used when you try again."
                                >
                                    {(close) => (
                                        <Environment
                                            site={site}
                                            onSaved={close}
                                        />
                                    )}
                                </FixDialog>
                            )}
                            <FixDialog
                                label={
                                    site.repository
                                        ? 'Edit deploy script'
                                        : 'Edit settings'
                                }
                                icon={<Terminal aria-hidden />}
                                title={
                                    site.repository
                                        ? 'Deploy script and settings'
                                        : 'Settings'
                                }
                                description="Saved now, used when you try again. Nothing runs on the server until then."
                            >
                                {(close) => (
                                    <Settings site={site} onSaved={close} />
                                )}
                            </FixDialog>
                            <Form
                                {...setup.form(site.id)}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        className="text-foreground"
                                        disabled={processing}
                                    >
                                        <RotateCw
                                            className={cn(
                                                processing && 'animate-spin',
                                            )}
                                            aria-hidden
                                        />
                                        Try again
                                    </Button>
                                )}
                            </Form>
                        </div>
                    </div>
                </div>
            ) : (
                <div className="flex items-start gap-3">
                    <span className="grid size-9 shrink-0 place-items-center rounded-[10px] bg-info-tint text-info">
                        <Spinner />
                    </span>
                    <div>
                        <h2 className="text-[15px] font-semibold">
                            Setting up {site.domain}
                        </h2>
                        <p className="text-[13px] text-muted-foreground">
                            Creating the site, its database and environment,
                            then deploying it. You can leave this page.
                        </p>
                    </div>
                </div>
            )}
            <TaskProgress task={task} />
        </section>
    );
}

/**
 * After a failed setup: an editor for one of the things that most often stop a
 * first deploy, opened from the alert so the reason stays in view underneath.
 */
function FixDialog({
    label,
    icon,
    title,
    description,
    children,
}: Readonly<{
    label: string;
    icon: ReactNode;
    title: string;
    description: string;
    children: (close: () => void) => ReactNode;
}>) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="text-foreground"
                >
                    {icon}
                    {label}
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                {children(() => setOpen(false))}
            </DialogContent>
        </Dialog>
    );
}

/* Overview ----------------------------------------------------------------- */

function Overview(props: Readonly<Props>) {
    const { site, database } = props;
    // A reload sends the DNS again a moment later; until then, keep the last answer.
    const lastDns = useRef(props.dns);
    lastDns.current = props.dns ?? lastDns.current;
    const dns = lastDns.current;
    const [shown, setShown] = useState<string | null>(null);
    const [copied, copy] = useClipboard();
    // Where the code that is served lives: the live release, or the WordPress install.
    const liveFolder = site.uses_releases
        ? `${site.root_path}/current`
        : site.type === 'wordpress'
          ? `${site.root_path}/public`
          : site.root_path;
    const sshLogin = `ssh ${site.system_user}@${site.server_ip}`;
    // Behind Cloudflare's proxy the address can't be checked, but Let's Encrypt still gets through.
    const sslReady =
        site.is_test_domain ||
        dns?.points_here === true ||
        dns?.status === 'proxied';

    async function revealWordPress() {
        const response = await fetch(wordpressPassword(site.id).url, {
            headers: { Accept: 'application/json' },
        });
        setShown((await response.json()).password);
    }

    return (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-12">
            <Panel title="Domain & SSL" className="xl:col-span-4">
                <dl className="space-y-2.5 text-[13.5px]">
                    <Row label="Domain">
                        <span className="font-mono text-xs break-all">
                            {site.domain}
                        </span>
                    </Row>
                    <Row label="DNS">
                        {site.is_test_domain ? (
                            <span className="text-muted-foreground">
                                Test domain: it reaches this server without any
                                DNS setup.
                            </span>
                        ) : dns ? (
                            <DnsSummary dns={dns} site={site} />
                        ) : (
                            <span className="inline-flex items-center gap-2 text-muted-foreground">
                                <Spinner /> Checking…
                            </span>
                        )}
                    </Row>
                    <Row label="HTTPS">
                        {site.ssl_status === 'issued' ? (
                            <span className="inline-flex items-center gap-1 text-ok">
                                <ShieldCheck className="size-4" aria-hidden />{' '}
                                On, renews automatically
                                {site.ssl_expires_at &&
                                    `, valid until ${new Date(site.ssl_expires_at).toLocaleDateString()}`}
                            </span>
                        ) : site.ssl_status === 'pending' ? (
                            <span className="inline-flex items-center gap-2">
                                <Spinner /> Issuing…
                            </span>
                        ) : (
                            <span className="text-muted-foreground">
                                {site.ssl_status === 'failed'
                                    ? (site.ssl_error ?? 'Failed')
                                    : 'Off'}
                            </span>
                        )}
                    </Row>
                    <Row label="Uptime">
                        {site.uptime === null ? (
                            <span className="text-muted-foreground">
                                Not checked yet. The monitor asks for the home
                                page every five minutes.
                            </span>
                        ) : site.uptime.status === 'up' ? (
                            <span className="text-ok">
                                Up
                                <span className="text-muted-foreground">
                                    {site.uptime.response_ms !== null &&
                                        `, answered in ${site.uptime.response_ms} ms`}
                                    , {timeAgo(site.uptime.checked_at)}
                                </span>
                            </span>
                        ) : (
                            <span className="text-err">
                                Down: {site.uptime.error}{' '}
                                <span className="text-muted-foreground">
                                    ({timeAgo(site.uptime.checked_at)})
                                </span>
                            </span>
                        )}
                    </Row>
                </dl>
                <div className="mt-4 flex flex-wrap gap-2">
                    {site.ssl_status !== 'issued' &&
                        site.ssl_status !== 'pending' && (
                            <Form
                                {...ssl.form(site.id)}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing }) => (
                                    <Button
                                        type="submit"
                                        size="sm"
                                        variant="outline"
                                        disabled={processing || !sslReady}
                                        title={
                                            sslReady
                                                ? undefined
                                                : 'Point the domain to this server first'
                                        }
                                    >
                                        <Lock aria-hidden />
                                        Issue SSL
                                    </Button>
                                )}
                            </Form>
                        )}
                    {site.status === 'active' &&
                        !site.is_test_domain &&
                        dns && <UpdateDnsButton dns={dns} site={site} />}
                    {site.status === 'active' && <ChangeDomain site={site} />}
                </div>
            </Panel>

            <Panel title="Live release" className="xl:col-span-4">
                <dl className="space-y-2.5 text-[13.5px]">
                    <Row label="Release">
                        <span className="font-mono text-xs">
                            {site.current_release ?? '—'}
                        </span>
                    </Row>
                    <Row label="Folder">
                        <span className="inline-flex items-start gap-1.5">
                            <span className="font-mono text-xs break-all">
                                {liveFolder}
                            </span>
                            <button
                                type="button"
                                onClick={() => copy(`cd ${liveFolder}`)}
                                className="shrink-0 rounded-[5px] text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label={`Copy cd ${liveFolder}`}
                                title="Copy the cd command for a terminal on the server"
                            >
                                {copied === `cd ${liveFolder}` ? (
                                    <Check className="size-3.5" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                            </button>
                        </span>
                    </Row>
                    <Row label="Runs as">
                        <span className="font-mono text-xs">
                            {site.system_user}
                        </span>
                    </Row>
                    <Row label="SSH">
                        <span className="inline-flex items-start gap-1.5">
                            <span className="font-mono text-xs break-all">
                                {sshLogin}
                            </span>
                            <button
                                type="button"
                                onClick={() => copy(sshLogin)}
                                className="shrink-0 rounded-[5px] text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label={`Copy ${sshLogin}`}
                                title="Works with the keys in Settings → SSH keys"
                            >
                                {copied === sshLogin ? (
                                    <Check className="size-3.5" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                            </button>
                        </span>
                        <Link
                            href={editSshKeys()}
                            className="mt-0.5 block w-fit text-[12px] font-semibold text-lime-text hover:underline"
                        >
                            Manage SSH keys
                        </Link>
                    </Row>
                    {site.node_port && (
                        <Row label="App port">
                            <span className="font-mono text-xs">
                                127.0.0.1:{site.node_port}
                            </span>
                        </Row>
                    )}
                </dl>
            </Panel>

            <Panel
                title={
                    site.type === 'wordpress'
                        ? 'WordPress'
                        : site.type === 'static'
                          ? 'Database'
                          : 'Database & Redis'
                }
                className="md:col-span-2 xl:col-span-4"
            >
                {site.type === 'wordpress' && (
                    <dl className="mb-3 space-y-2.5 text-[13.5px]">
                        <Row label="Admin">
                            <a
                                href={`${site.url}/wp-admin/`}
                                target="_blank"
                                rel="noreferrer"
                                className="font-semibold text-lime-text hover:underline"
                            >
                                {site.wordpress_admin_user}
                            </a>
                        </Row>
                        <Row label="Password">
                            {shown ? (
                                <span className="flex items-center gap-2">
                                    <code className="font-mono text-xs break-all">
                                        {shown}
                                    </code>
                                    <button
                                        type="button"
                                        onClick={() => copy(shown)}
                                        className="rounded-[5px] text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        aria-label="Copy password"
                                    >
                                        {copied === shown ? (
                                            <Check className="size-3.5" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                    </button>
                                </span>
                            ) : (
                                <button
                                    type="button"
                                    onClick={revealWordPress}
                                    className="inline-flex items-center gap-1 rounded-[5px] font-semibold text-lime-text hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <Eye className="size-3.5" aria-hidden />{' '}
                                    Show
                                </button>
                            )}
                        </Row>
                    </dl>
                )}
                {database ? (
                    <dl className="space-y-2.5 text-[13.5px]">
                        <Row label={database.engine}>
                            <span className="font-mono text-xs">
                                {database.name}
                            </span>
                        </Row>
                        <Row label="User">
                            <span className="font-mono text-xs">
                                {database.username}
                            </span>
                        </Row>
                        <Row label="Manage">
                            <span className="flex flex-wrap gap-x-3">
                                {database.status === 'active' && (
                                    <Link
                                        href={showDatabase(database.id)}
                                        className="font-semibold text-lime-text hover:underline"
                                    >
                                        Browse data
                                    </Link>
                                )}
                                <Link
                                    href={databasesIndex()}
                                    className="font-semibold text-lime-text hover:underline"
                                >
                                    Credentials and password
                                </Link>
                            </span>
                        </Row>
                    </dl>
                ) : (
                    <p className="text-[13px] text-muted-foreground">
                        No database. Create one on the Databases page if the
                        site needs it.
                    </p>
                )}
                {(props.redis !== null || props.redisAvailable) && (
                    <RedisSection
                        site={site}
                        redis={props.redis}
                        firstOnServer={props.redisFirstOnServer}
                    />
                )}
            </Panel>
        </div>
    );
}

/* Redis -------------------------------------------------------------------- */

type RedisCredentials = {
    host: string;
    port: number;
    username: string;
    password: string;
    prefix: string;
    database: number;
    cache_database: number;
};

function RedisSection({
    site,
    redis,
    firstOnServer,
}: Readonly<{
    site: SiteDetail;
    redis: RedisDetails | null;
    firstOnServer: boolean;
}>) {
    const isAdmin = useIsAdmin();
    const [credentials, setCredentials] = useState<RedisCredentials | null>(
        null,
    );
    const [copied, copy] = useClipboard();
    const where =
        site.type === 'wordpress' ? 'wp-config.php' : "the site's .env";

    async function reveal() {
        const response = await fetch(redisCredentials(site.id).url, {
            headers: { Accept: 'application/json' },
        });
        setCredentials(await response.json());
    }

    if (redis === null) {
        return (
            <div className="mt-4 border-t pt-4">
                <p className="mb-3 text-[13px] text-muted-foreground">
                    No Redis. The site gets its own Redis user, and the settings
                    are written into {where}.
                </p>
                <AddRedis
                    site={site}
                    firstOnServer={firstOnServer}
                    where={where}
                />
            </div>
        );
    }

    const busy = redis.status === 'creating' || redis.status === 'removing';

    return (
        <div className="mt-4 border-t pt-4">
            <dl className="space-y-2.5 text-[13.5px]">
                <Row label="Redis">
                    <span className="inline-flex flex-wrap items-center gap-2">
                        <span className="font-mono text-xs">
                            {redis.username}
                        </span>
                        {redis.status !== 'active' && (
                            <Tag
                                tone={
                                    redis.status === 'failed' ? 'bad' : 'info'
                                }
                                busy={busy}
                            >
                                {redis.status === 'creating'
                                    ? 'Setting up'
                                    : redis.status === 'removing'
                                      ? 'Removing'
                                      : 'Failed'}
                            </Tag>
                        )}
                    </span>
                </Row>
                <Row label="Keys">
                    <span className="font-mono text-xs">{redis.prefix}*</span>
                </Row>
                <Row label="Databases">
                    <span className="font-mono text-xs">
                        {site.type === 'laravel'
                            ? `${redis.database} (queues), ${redis.cache_database} (cache)`
                            : redis.database}
                    </span>
                </Row>
                <Row label="Password">
                    {credentials ? (
                        <span className="flex items-center gap-2">
                            <code className="font-mono text-xs break-all">
                                {credentials.password}
                            </code>
                            <button
                                type="button"
                                onClick={() => copy(credentials.password)}
                                className="rounded-[5px] text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                aria-label="Copy Redis password"
                            >
                                {copied === credentials.password ? (
                                    <Check className="size-3.5" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                            </button>
                        </span>
                    ) : (
                        <button
                            type="button"
                            onClick={reveal}
                            className="inline-flex items-center gap-1 rounded-[5px] font-semibold text-lime-text hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            <Eye className="size-3.5" aria-hidden /> Show
                        </button>
                    )}
                </Row>
            </dl>
            {!busy && (
                <div className="mt-3 flex flex-wrap gap-2">
                    {redis.status === 'failed' && (
                        <Form
                            {...addRedis.form(site.id)}
                            options={{ preserveScroll: true }}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="outline"
                                    disabled={processing}
                                >
                                    <RotateCw aria-hidden />
                                    Try again
                                </Button>
                            )}
                        </Form>
                    )}
                    {redis.status === 'active' && (
                        <Form
                            {...resetRedisPassword.form(site.id)}
                            options={{ preserveScroll: true }}
                            onBefore={() =>
                                window.confirm(
                                    `Give ${redis.username} a new Redis password? The panel writes it into ${where} and reloads the site.`,
                                )
                            }
                            onSuccess={() => setCredentials(null)}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="outline"
                                    disabled={processing}
                                >
                                    <RotateCcw aria-hidden />
                                    Reset password
                                </Button>
                            )}
                        </Form>
                    )}
                    {isAdmin && (
                        <Form
                            {...removeRedis.form(site.id)}
                            options={{ preserveScroll: true }}
                            onBefore={() =>
                                window.confirm(
                                    site.type === 'laravel'
                                        ? `Remove Redis from ${site.domain}? Its Redis user and data are deleted, and the cache, queue and sessions go back to the database driver.`
                                        : `Remove Redis from ${site.domain}? Its Redis user and data are deleted, and the settings are taken out of ${where}.`,
                                )
                            }
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="ghost"
                                    className="text-destructive"
                                    disabled={processing}
                                >
                                    <Trash2 aria-hidden />
                                    Remove Redis
                                </Button>
                            )}
                        </Form>
                    )}
                </div>
            )}
        </div>
    );
}

function AddRedis({
    site,
    firstOnServer,
    where,
}: Readonly<{ site: SiteDetail; firstOnServer: boolean; where: string }>) {
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button size="sm" variant="outline">
                    <Plus aria-hidden />
                    Add Redis
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Add Redis to {site.domain}?</DialogTitle>
                    <DialogDescription>
                        The site gets its own Redis user. It can only reach its
                        own keys, and has its own databases, so clearing its
                        cache leaves other sites alone.
                    </DialogDescription>
                </DialogHeader>
                <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                    <li>The username and password are written into {where}.</li>
                    {site.type === 'laravel' && (
                        <>
                            <li>
                                The cache, queue and sessions switch to Redis.
                                People who are signed in are signed out once.
                            </li>
                            <li>
                                Jobs still waiting in the old queue are not
                                moved over.
                            </li>
                        </>
                    )}
                    {site.type === 'wordpress' && (
                        <li>
                            WordPress uses them once an object cache plugin,
                            such as Redis Object Cache, is installed.
                        </li>
                    )}
                </ul>
                {firstOnServer && (
                    <Notice
                        tone="warn"
                        title={`First site with Redis on ${site.server?.name}`}
                    >
                        Redis on this server will require a username and
                        password from now on. Anything that connects without one
                        loses access, such as an app set up outside the panel.
                    </Notice>
                )}
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline">Cancel</Button>
                    </DialogClose>
                    <Form
                        {...addRedis.form(site.id)}
                        options={{ preserveScroll: true }}
                        onSuccess={() => setOpen(false)}
                    >
                        {({ processing }) => (
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                Add Redis
                            </Button>
                        )}
                    </Form>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/* Deployments -------------------------------------------------------------- */

function Deployments({
    site,
    deployments,
    total,
    activeDeployment,
    selectedId,
    onSelect,
    recentTasks,
}: Readonly<{
    site: SiteDetail;
    deployments: DeploymentItem[];
    total: number;
    activeDeployment: TaskDetail | null;
    selectedId: number | null;
    onSelect: (id: number) => void;
    recentTasks: TaskSummary[];
}>) {
    if (!site.uses_releases) {
        return (
            <Panel
                flush
                title="Activity"
                description="What the panel has run for this site."
            >
                <TaskList
                    tasks={recentTasks}
                    empty="Nothing has run for this site yet."
                />
            </Panel>
        );
    }

    const other = recentTasks.filter(
        (t) => !t.name.startsWith('Deploy') && !t.name.startsWith('Roll back'),
    );

    return (
        <>
            <DeploymentsBrowser
                site={site}
                deployments={deployments}
                total={total}
                activeDeployment={activeDeployment}
                selectedId={selectedId}
                onSelect={onSelect}
            />
            {other.length > 0 && (
                <Panel
                    flush
                    title="Other activity"
                    description="Setup, SSL and other tasks."
                >
                    <TaskList tasks={other} empty="None yet." />
                </Panel>
            )}
        </>
    );
}

/** Shown on the other tabs while a deploy runs, with a way to its live log. */
function DeployingBanner({
    task,
    deployment,
    onOpen,
}: Readonly<{
    task: TaskDetail;
    deployment: DeploymentItem | undefined;
    onOpen: (id: number) => void;
}>) {
    const done = task.steps.filter(
        (s) => s.status === 'done' || s.status === 'skipped',
    ).length;
    const current = task.steps.find((s) => s.status === 'running');

    return (
        <div
            role="status"
            className="flex flex-wrap items-center gap-3 rounded-xl border bg-card px-4 py-3 shadow-card"
        >
            <span className="grid size-8 place-items-center rounded-full bg-info-tint text-info">
                <Rocket aria-hidden className="size-4" />
            </span>
            <div className="min-w-0 flex-1">
                <p className="truncate text-[13.5px] font-semibold">
                    Deploying
                    {deployment?.commit_sha && (
                        <span className="ml-2 font-mono text-[12.5px] font-normal text-muted-foreground">
                            {deployment.commit_sha.slice(0, 7)}
                        </span>
                    )}
                </p>
                <p className="truncate text-[12.5px] text-muted-foreground">
                    {current ? current.name : 'Starting'} · step{' '}
                    {Math.min(done + 1, Math.max(task.steps.length, 1))} of{' '}
                    {Math.max(task.steps.length, 1)} ·{' '}
                    {duration(task.started_at, null)}
                </p>
            </div>
            <div
                aria-hidden
                className="hidden h-1.5 w-40 overflow-hidden rounded-full bg-wash sm:block"
            >
                <div
                    className="h-full rounded-full bg-info transition-[width] duration-500"
                    style={{
                        width: `${task.steps.length ? (done / task.steps.length) * 100 : 5}%`,
                    }}
                />
            </div>
            {deployment && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => onOpen(deployment.id)}
                >
                    View live log
                </Button>
            )}
        </div>
    );
}

function TaskList({
    tasks,
    empty,
}: Readonly<{ tasks: TaskSummary[]; empty: string }>) {
    if (tasks.length === 0) {
        return (
            <p className="px-5 pb-5 text-[13px] text-muted-foreground">
                {empty}
            </p>
        );
    }

    return (
        <ul className="row-list px-5 pb-1 text-[13.5px]">
            {tasks.map((task) => (
                <li key={task.id} className="justify-between">
                    <Link
                        href={showTask(task.id)}
                        className="min-w-0 truncate font-semibold hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        {task.name}
                    </Link>
                    <span className="flex shrink-0 items-center gap-3 text-[12.5px] text-muted-foreground">
                        <span className="hidden sm:inline">
                            {timeAgo(task.started_at ?? task.created_at)}
                        </span>
                        <TaskStatusBadge status={task.status} />
                    </span>
                </li>
            ))}
        </ul>
    );
}

/* Settings ----------------------------------------------------------------- */

/** A checkbox with its label and help on a sunken tile, the whole tile clickable. */
const optionTile =
    'flex cursor-pointer items-start gap-3 rounded-[14px] bg-secondary p-3.5 text-[13.5px] shadow-[inset_0_0_0_1px_var(--border)]';

function Settings({
    site,
    onSaved,
}: Readonly<{ site: SiteDetail; onSaved?: () => void }>) {
    const form = useForm({
        branch: site.branch ?? '',
        auto_deploy: site.auto_deploy,
        wait_for_checks: site.wait_for_checks,
        deploy_script: site.deploy_script ?? '',
        aliases: site.aliases.join(', '),
        redirect_aliases: site.redirect_aliases,
        php_version: site.php_version ?? '',
        node_version: site.node_version ?? '',
        web_directory: site.web_directory,
        spa_fallback: site.spa_fallback,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            aliases: data.aliases.split(/[\s,]+/).filter(Boolean),
            php_version: data.php_version || null,
            node_version: data.node_version || null,
        }));
        form.put(settings(site.id).url, {
            preserveScroll: true,
            onSuccess: onSaved,
        });
    }

    const phpChanged =
        site.php_version !== null && form.data.php_version !== site.php_version;
    const nodeChanged =
        site.node_version !== null &&
        form.data.node_version !== site.node_version;
    const tile = optionTile;

    return (
        <form onSubmit={submit} className="space-y-5">
            <div className="grid gap-4 sm:grid-cols-2">
                {site.repository && (
                    <SettingField
                        label="Branch"
                        htmlFor="branch"
                        error={form.errors.branch}
                    >
                        <Input
                            id="branch"
                            value={form.data.branch}
                            onChange={(e) =>
                                form.setData('branch', e.target.value)
                            }
                            className="font-mono"
                        />
                    </SettingField>
                )}
                {site.php_version && (
                    <SettingField
                        label="PHP version"
                        htmlFor="php_version"
                        error={form.errors.php_version}
                    >
                        <NativeSelect
                            id="php_version"
                            value={form.data.php_version}
                            onChange={(e) =>
                                form.setData('php_version', e.target.value)
                            }
                        >
                            {site.server_php.map((v) => (
                                <option key={v} value={v}>
                                    PHP {v}
                                </option>
                            ))}
                        </NativeSelect>
                    </SettingField>
                )}
                {site.node_version && (
                    <SettingField
                        label="Node.js version"
                        htmlFor="node_version"
                        error={form.errors.node_version}
                    >
                        <NativeSelect
                            id="node_version"
                            value={form.data.node_version}
                            onChange={(e) =>
                                form.setData('node_version', e.target.value)
                            }
                        >
                            {site.server_node.map((v) => (
                                <option key={v} value={v}>
                                    Node.js {v}
                                </option>
                            ))}
                        </NativeSelect>
                    </SettingField>
                )}
                {site.type !== 'node' && site.uses_releases && (
                    <SettingField
                        label="Web folder"
                        htmlFor="web_directory"
                        error={form.errors.web_directory}
                    >
                        <Input
                            id="web_directory"
                            value={form.data.web_directory}
                            onChange={(e) =>
                                form.setData('web_directory', e.target.value)
                            }
                            className="font-mono"
                        />
                    </SettingField>
                )}
                <SettingField
                    label="Aliases"
                    htmlFor="aliases"
                    error={firstError(form.errors, 'aliases')}
                >
                    <Input
                        id="aliases"
                        value={form.data.aliases}
                        onChange={(e) =>
                            form.setData('aliases', e.target.value)
                        }
                        className="font-mono"
                        placeholder="www.example.com"
                    />
                </SettingField>
            </div>
            {form.data.aliases.trim() !== '' && (
                <label className={tile}>
                    <Checkbox
                        checked={form.data.redirect_aliases}
                        onCheckedChange={(on) =>
                            form.setData('redirect_aliases', on === true)
                        }
                    />
                    <span>
                        <span className="font-semibold">
                            Redirect aliases to {site.domain}
                        </span>
                        <span className="mt-0.5 block text-[12.5px] text-muted-foreground">
                            Visitors to an alias, such as www, are sent to the
                            main domain with a permanent (301) redirect, so
                            search engines see one address.
                        </span>
                    </span>
                </label>
            )}
            {(phpChanged || nodeChanged) && site.status === 'active' && (
                <p className="flex items-center gap-2 rounded-[11px] bg-warn-tint px-3.5 py-2.5 text-[13px] text-warn">
                    <AlertTriangle className="size-4 shrink-0" aria-hidden />{' '}
                    Changing {phpChanged ? 'PHP' : 'Node.js'} sets the site up
                    again and redeploys it.
                </p>
            )}
            {site.repository && site.via_github_app && (
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className={tile}>
                        <Checkbox
                            checked={form.data.auto_deploy}
                            onCheckedChange={(on) =>
                                form.setData('auto_deploy', on === true)
                            }
                            className="mt-0.5"
                        />
                        <span className="font-semibold">
                            Deploy on every push to{' '}
                            <span className="font-mono">
                                {form.data.branch}
                            </span>
                        </span>
                    </label>
                    <label className={tile}>
                        <Checkbox
                            checked={form.data.wait_for_checks}
                            disabled={!form.data.auto_deploy}
                            onCheckedChange={(on) =>
                                form.setData('wait_for_checks', on === true)
                            }
                            className="mt-0.5"
                        />
                        <span>
                            <span className="font-semibold">
                                Wait for GitHub checks to pass before deploying
                                a push
                            </span>
                            <span className="mt-0.5 block text-[12.5px] text-muted-foreground">
                                A push is deployed once its GitHub Actions or
                                other CI checks pass, and skipped if any fail. A
                                repository with no checks deploys after two
                                minutes.
                            </span>
                        </span>
                    </label>
                </div>
            )}
            {site.type === 'static' && (
                <label className={tile}>
                    <Checkbox
                        checked={form.data.spa_fallback}
                        onCheckedChange={(on) =>
                            form.setData('spa_fallback', on === true)
                        }
                    />
                    Single-page app: send unknown paths to index.html
                </label>
            )}
            {site.repository && (
                <SettingField
                    label="Deploy script"
                    htmlFor="deploy_script"
                    error={form.errors.deploy_script}
                    hint="Runs in each new release folder as the site's own user, before it goes live. If it fails, the live site is untouched."
                >
                    <Textarea
                        id="deploy_script"
                        value={form.data.deploy_script}
                        onChange={(e) =>
                            form.setData('deploy_script', e.target.value)
                        }
                        className="min-h-40 bg-secondary font-mono text-xs"
                        spellCheck={false}
                    />
                </SettingField>
            )}
            <SaveBar
                dirty={form.isDirty}
                processing={form.processing}
                onDiscard={() => {
                    form.reset();
                    form.clearErrors();
                }}
                label="Save settings"
            />
            {site.repository && site.via_github_app && onSaved && (
                <AutoDeployStatus site={site} />
            )}
            {site.deploy_key && onSaved && (
                <div className="space-y-3 border-t pt-5">
                    <h3 className="text-[14px] font-semibold">Deploy key</h3>
                    <SiteDeployKey site={site} deployKey={site.deploy_key} />
                </div>
            )}
            {site.repository && onSaved && (
                <div className="space-y-3 border-t pt-5">
                    <h3 className="text-[14px] font-semibold">Deploy hook</h3>
                    <DeployHook site={site} />
                </div>
            )}
        </form>
    );
}

function AutoDeployStatus({ site }: Readonly<{ site: SiteDetail }>) {
    const [result, setResult] = useState(site.auto_deploy_check);
    const [checking, setChecking] = useState(false);
    const [error, setError] = useState<string | null>(null);

    // A check run in the background, after setup or a settings change, arrives with the page.
    useEffect(
        () => setResult(site.auto_deploy_check),
        [site.auto_deploy_check],
    );

    function check() {
        setChecking(true);
        setError(null);
        requestJson<AutoDeployCheckResult>(autoDeployCheck(site.id).url, {
            method: 'POST',
        })
            .then(setResult)
            .catch((e: Error) => setError(e.message))
            .finally(() => setChecking(false));
    }

    return (
        <section className="space-y-3 border-t pt-5">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 className="text-[14px] font-semibold">
                        Auto-deploy check
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        Whether a push to{' '}
                        <span className="font-mono">{site.branch}</span> would
                        reach the panel and deploy. It runs when the site is
                        connected and when auto deploy is turned on, and a
                        problem opens an alert. A push that was not deployed
                        within 10 minutes opens one too.
                    </p>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={check}
                    disabled={checking}
                >
                    {checking ? <Spinner /> : <ShieldCheck aria-hidden />}
                    Check now
                </Button>
            </div>
            {error && <p className="text-sm text-destructive">{error}</p>}
            {result ? (
                <>
                    <ul className="space-y-2">
                        {result.items.map((item) => (
                            <li key={item.label} className="flex gap-2 text-sm">
                                {item.status === 'ok' ? (
                                    <Check
                                        className="mt-0.5 size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-label="Working"
                                    />
                                ) : item.status === 'warning' ? (
                                    <AlertTriangle
                                        className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400"
                                        aria-label="Warning"
                                    />
                                ) : (
                                    <X
                                        className="mt-0.5 size-4 shrink-0 text-destructive"
                                        aria-label="Not working"
                                    />
                                )}
                                <span>
                                    <span className="font-medium">
                                        {item.label}
                                    </span>{' '}
                                    <span className="text-muted-foreground">
                                        {item.detail}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                    <p className="text-xs text-muted-foreground">
                        {result.passed
                            ? 'Pushes should deploy.'
                            : 'Pushes will not deploy until this is fixed.'}{' '}
                        Checked {timeAgo(result.checked_at)}.
                    </p>
                </>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Not checked yet.
                </p>
            )}
        </section>
    );
}

function SiteDeployKey({
    site,
    deployKey,
}: Readonly<{
    site: SiteDetail;
    deployKey: { public_key: string; add_url: string };
}>) {
    const [copied, copy] = useClipboard();

    return (
        <section className="space-y-3">
            <p className="text-[13px] text-muted-foreground">
                The panel reads{' '}
                <span className="font-mono">{site.repository}</span> with this
                key instead of the GitHub App. It must stay under the
                repository&rsquo;s Settings → Deploy keys on GitHub, read-only.
                GitHub does not tell the panel about pushes this way: to deploy
                on every push, add the deploy hook below as a webhook on the
                repository.
            </p>
            <div className="flex gap-2">
                <Input
                    readOnly
                    aria-label="Deploy key"
                    value={deployKey.public_key}
                    className="font-mono text-xs"
                    onFocus={(e) => e.target.select()}
                />
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => copy(deployKey.public_key)}
                >
                    {copied === deployKey.public_key ? <Check /> : <Copy />}
                    Copy
                </Button>
                <Button type="button" variant="outline" asChild>
                    <a
                        href={deployKey.add_url}
                        target="_blank"
                        rel="noreferrer"
                    >
                        <ExternalLink />
                        Add on GitHub
                    </a>
                </Button>
            </div>
        </section>
    );
}

function DeployHook({ site }: Readonly<{ site: SiteDetail }>) {
    const [copied, copy] = useClipboard();
    const url = site.deploy_hook_url;

    return (
        <section className="space-y-3">
            <div>
                <p className="text-[13px] text-muted-foreground">
                    A secret URL that deploys the newest commit on{' '}
                    <span className="font-mono">{site.branch}</span> when
                    something posts to it, such as the last step of a CI job.
                    Anyone with the URL can deploy, so keep it in your CI
                    secrets.
                </p>
            </div>
            {url ? (
                <>
                    <div className="flex items-center gap-2">
                        <Input
                            readOnly
                            value={url}
                            className="font-mono text-xs"
                            aria-label="Deploy hook URL"
                            onFocus={(e) => e.target.select()}
                        />
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            onClick={() => copy(url)}
                            aria-label="Copy the deploy hook URL"
                        >
                            {copied === url ? (
                                <Check aria-hidden />
                            ) : (
                                <Copy aria-hidden />
                            )}
                        </Button>
                    </div>
                    <pre className="overflow-x-auto rounded-[11px] bg-secondary p-3 font-mono text-xs shadow-[inset_0_0_0_1px_var(--border)]">
                        curl -fsS -X POST &quot;$DEPLOY_HOOK_URL&quot;
                    </pre>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                if (
                                    window.confirm(
                                        'Make a new URL? The current one stops working, so update it wherever it is used.',
                                    )
                                ) {
                                    router.post(
                                        storeDeployHook(site.id).url,
                                        {},
                                        { preserveScroll: true },
                                    );
                                }
                            }}
                        >
                            <RotateCw aria-hidden />
                            New URL
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="text-destructive"
                            onClick={() => {
                                if (
                                    window.confirm(
                                        'Turn off the deploy hook? Calls to its URL stop deploying.',
                                    )
                                ) {
                                    router.delete(
                                        destroyDeployHook(site.id).url,
                                        { preserveScroll: true },
                                    );
                                }
                            }}
                        >
                            Turn off
                        </Button>
                    </div>
                </>
            ) : (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() =>
                        router.post(
                            storeDeployHook(site.id).url,
                            {},
                            { preserveScroll: true },
                        )
                    }
                >
                    Make a deploy hook URL
                </Button>
            )}
        </section>
    );
}

/* Environment -------------------------------------------------------------- */

function Environment({
    site,
    onSaved,
}: Readonly<{ site: SiteDetail; onSaved?: () => void }>) {
    const [contents, setContents] = useState<string | null>(null);
    const [original, setOriginal] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [clearCaches, setClearCaches] = useState(true);
    const [cacheConfig, setCacheConfig] = useState(true);
    const laravel = site.type === 'laravel';

    useEffect(() => {
        fetch(environment(site.id).url, {
            headers: { Accept: 'application/json' },
        })
            .then(async (response) => {
                const body = await response.json();

                if (!response.ok) {
                    throw new Error(body.message ?? 'Could not read the file.');
                }

                setContents(body.contents);
                setOriginal(body.contents);
            })
            .catch((e: Error) => setError(e.message));
    }, [site.id]);

    function save(event: FormEvent) {
        event.preventDefault();
        router.put(
            updateEnvironment(site.id).url,
            {
                contents: contents ?? '',
                ...(laravel && {
                    clear_caches: clearCaches,
                    cache_config: cacheConfig,
                }),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: () => {
                    setOriginal(contents ?? '');
                    onSaved?.();
                },
            },
        );
    }

    if (error) {
        return <p className="text-[13px] text-err">{error}</p>;
    }

    if (contents === null) {
        return (
            <p className="flex items-center gap-2 text-[13px] text-muted-foreground">
                <Spinner /> Reading .env from the server…
            </p>
        );
    }

    const notLive = site.status !== 'active';

    // The setup writes .env (from .env.example, plus the database and app key)
    // once it has the code. Saving one before that would make it skip those values.
    if (notLive && original.trim() === '') {
        return (
            <p className="text-[13px] text-muted-foreground">
                The setup stopped before it created the{' '}
                <code className="font-mono text-xs">.env</code> file, so there
                is nothing to edit yet.
            </p>
        );
    }

    return (
        <form onSubmit={save} className="space-y-3">
            {!notLive && (
                <p className="text-[13px] text-muted-foreground">
                    The site&apos;s{' '}
                    <code className="font-mono text-xs">.env</code>, read live
                    from the server. It is shared by every release.
                    {!laravel && ' Saving restarts the app.'}
                </p>
            )}
            <Label htmlFor="env" className="sr-only">
                Environment file
            </Label>
            <Textarea
                id="env"
                value={contents}
                onChange={(e) => setContents(e.target.value)}
                className="min-h-96 bg-secondary font-mono text-xs leading-relaxed"
                spellCheck={false}
            />
            {laravel && !notLive && (
                <fieldset className="space-y-2">
                    <legend className="mb-2 text-[13px] font-semibold">
                        After saving
                    </legend>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <label className={optionTile}>
                            <Checkbox
                                checked={clearCaches}
                                onCheckedChange={(on) =>
                                    setClearCaches(on === true)
                                }
                                className="mt-0.5"
                            />
                            <span>
                                <span className="font-semibold">
                                    Clear the caches
                                </span>
                                <code className="mt-0.5 block font-mono text-[12px] text-muted-foreground">
                                    php artisan optimize:clear
                                </code>
                            </span>
                        </label>
                        <label className={optionTile}>
                            <Checkbox
                                checked={cacheConfig}
                                onCheckedChange={(on) =>
                                    setCacheConfig(on === true)
                                }
                                className="mt-0.5"
                            />
                            <span>
                                <span className="font-semibold">
                                    Cache the configuration
                                </span>
                                <code className="mt-0.5 block font-mono text-[12px] text-muted-foreground">
                                    php artisan config:cache
                                </code>
                            </span>
                        </label>
                    </div>
                    {!cacheConfig && !clearCaches && (
                        <p className="text-[12.5px] text-muted-foreground">
                            If the configuration is cached, the site keeps using
                            the old values until the next deploy.
                        </p>
                    )}
                </fieldset>
            )}
            <SaveBar
                dirty={contents !== original}
                processing={saving}
                onDiscard={() => setContents(original)}
                label="Save .env"
            />
        </form>
    );
}

/* Commands ----------------------------------------------------------------- */

const suggestedCommands: Record<string, string[]> = {
    laravel: [
        'php artisan migrate:status',
        'php artisan optimize:clear',
        'php artisan queue:restart',
        'php artisan about',
    ],
    php: ['composer install --no-dev', 'php -v'],
    node: ['npm ls --depth=0', 'node -v'],
    static: ['ls -la'],
    wordpress: ['wp plugin list', 'wp cache flush', 'wp core version'],
};

function Commands({
    site,
    commands,
    latest,
}: Readonly<{
    site: SiteDetail;
    commands: CommandItem[];
    latest: (TaskDetail & { command: string }) | null;
}>) {
    const form = useForm({ command: '' });
    const running = latest !== null && !isFinished(latest.status);
    const where = site.uses_releases
        ? 'current'
        : site.type === 'wordpress'
          ? 'public'
          : '';

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(runCommand(site.id).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    return (
        <div className="grid grid-cols-1 gap-4 xl:grid-cols-12">
            <div
                className={cn(
                    'flex min-w-0 flex-col gap-4',
                    commands.length > 1 ? 'xl:col-span-8' : 'xl:col-span-12',
                )}
            >
                <Panel
                    title="Run a command"
                    description="One-off commands on the server, in the site's folder."
                >
                    <form onSubmit={submit} className="space-y-2">
                        <Label htmlFor="command">Command</Label>
                        <p className="text-[12.5px] text-muted-foreground">
                            Runs as{' '}
                            <code className="font-mono text-xs">
                                {site.system_user}
                            </code>{' '}
                            in{' '}
                            <code className="font-mono text-xs">
                                {site.root_path}
                                {where && `/${where}`}
                            </code>
                            , with the site&apos;s PHP and Node.js. It waits for
                            a running deploy to finish first, and stops after 15
                            minutes.
                        </p>
                        <div className="flex gap-2">
                            <Input
                                id="command"
                                value={form.data.command}
                                onChange={(e) =>
                                    form.setData('command', e.target.value)
                                }
                                placeholder={
                                    suggestedCommands[site.type]?.[0] ??
                                    'ls -la'
                                }
                                className="font-mono text-sm"
                                autoComplete="off"
                                spellCheck={false}
                            />
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    form.data.command.trim() === ''
                                }
                            >
                                {form.processing && <Spinner />}
                                Run
                            </Button>
                        </div>
                        <InputError message={form.errors.command} />
                        <div className="flex flex-wrap gap-1.5">
                            {(suggestedCommands[site.type] ?? []).map(
                                (command) => (
                                    <button
                                        key={command}
                                        type="button"
                                        onClick={() =>
                                            form.setData('command', command)
                                        }
                                        className="h-7 rounded-[8px] bg-wash px-2.5 font-mono text-xs text-secondary-foreground/80 transition-colors hover:bg-secondary hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        {command}
                                    </button>
                                ),
                            )}
                        </div>
                    </form>
                </Panel>

                {latest && (
                    <Panel
                        title={
                            <>
                                <code className="min-w-0 truncate font-mono text-[13.5px]">
                                    {latest.command}
                                </code>
                                <TaskStatusBadge status={latest.status} />
                            </>
                        }
                        action={
                            <Link
                                href={showTask(latest.id)}
                                className="rounded-[7px] text-[12.5px] font-semibold text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                Task #{latest.id}
                            </Link>
                        }
                    >
                        <TaskOutput text={latest.output} live={running} />
                    </Panel>
                )}
            </div>

            {commands.length > 1 && (
                <Panel
                    flush
                    title="Earlier commands"
                    className="h-fit xl:col-span-4"
                >
                    <ul className="row-list px-5 pb-1 text-[13.5px]">
                        {commands.slice(1).map((item) => (
                            <li key={item.id} className="flex-wrap gap-y-1">
                                <code className="min-w-0 flex-1 basis-32 truncate font-mono text-xs">
                                    {item.command}
                                </code>
                                <TaskStatusBadge status={item.status} />
                                <span className="hidden text-[12px] text-muted-foreground sm:inline">
                                    {item.created_at &&
                                        timeAgo(item.created_at)}
                                </span>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() =>
                                        form.setData('command', item.command)
                                    }
                                >
                                    Use again
                                </Button>
                                <Link
                                    href={showTask(item.id)}
                                    className="rounded-[5px] text-[12px] font-semibold text-lime-text hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    Output
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}
        </div>
    );
}

/* Logs --------------------------------------------------------------------- */

type LogResult = {
    source: string;
    path: string;
    exists: boolean;
    contents: string;
    latest_error: { at: string; messages: string[] } | null;
};

function Logs({ site }: Readonly<{ site: SiteDetail }>) {
    const [source, setSource] = useState(site.log_sources[0]?.key ?? 'nginx');
    const [log, setLog] = useState<LogResult | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [reload, setReload] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError(null);

        fetch(siteLogs(site.id, { query: { source } }).url, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then(async (response) => {
                const body = await response.json();

                if (!response.ok) {
                    throw new Error(body.message ?? 'Could not read the log.');
                }

                setLog(body);
            })
            .catch((e: Error) => {
                if (e.name !== 'AbortError') {
                    setError(e.message);
                }
            })
            .finally(() => setLoading(false));

        return () => controller.abort();
    }, [site.id, source, reload]);

    return (
        <Panel
            title="Logs"
            description="Read live from the server."
            action={
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={() => setReload((n) => n + 1)}
                    disabled={loading}
                >
                    <RotateCw
                        className={cn(loading && 'animate-spin')}
                        aria-hidden
                    />
                    Refresh
                </Button>
            }
            bodyClassName="space-y-3"
        >
            <Segmented
                label="Log"
                options={site.log_sources.map(
                    (item) => [item.key, item.label] as const,
                )}
                value={source}
                onChange={setSource}
            />

            {error ? (
                <p className="text-[13px] text-err">{error}</p>
            ) : log === null || log.source !== source ? (
                <p className="flex items-center gap-2 text-[13px] text-muted-foreground">
                    <Spinner /> Reading the log from the server…
                </p>
            ) : !log.exists ? (
                <p className="rounded-[14px] bg-secondary p-4 text-[13px] text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]">
                    {log.path ? (
                        <>
                            <code className="font-mono text-xs">
                                {log.path}
                            </code>{' '}
                            does not exist yet. Nothing has been logged.
                        </>
                    ) : (
                        'Nothing has been logged yet.'
                    )}
                    {source === 'app' && site.type === 'wordpress' && (
                        <>
                            {' '}
                            WordPress only writes it when{' '}
                            <code className="font-mono text-xs">
                                WP_DEBUG_LOG
                            </code>{' '}
                            is on in wp-config.php.
                        </>
                    )}
                </p>
            ) : (
                <>
                    {log.latest_error && (
                        <div
                            role="alert"
                            className="rounded-[14px] bg-err-tint px-4 py-3 text-[13px]"
                        >
                            <p className="flex items-center gap-2 font-semibold text-err">
                                <AlertTriangle
                                    className="size-4 shrink-0"
                                    aria-hidden
                                />
                                Latest error, {log.latest_error.at}
                            </p>
                            <ol className="mt-2 space-y-1 font-mono text-xs break-all">
                                {log.latest_error.messages.map((message) => (
                                    <li key={message}>{message}</li>
                                ))}
                            </ol>
                            {log.latest_error.messages.length > 1 && (
                                <p className="mt-2 text-xs text-muted-foreground">
                                    Logged together, in this order. The first is
                                    usually the cause.
                                </p>
                            )}
                        </div>
                    )}
                    <p className="text-[12.5px] text-muted-foreground">
                        The last 300 lines of{' '}
                        <code className="font-mono text-xs">{log.path}</code>,
                        newest first.
                    </p>
                    {log.contents === '' ? (
                        <p className="text-[13px] text-muted-foreground">
                            The log is empty.
                        </p>
                    ) : (
                        <TaskOutput
                            text={newestFirst(log.contents)}
                            live={false}
                            pinToBottom={false}
                        />
                    )}
                </>
            )}
        </Panel>
    );
}

/**
 * Put a log's newest entry first. An entry starts at a line that opens with a timestamp
 * (Laravel and WordPress "[2026-…" or "[02-Dec-…", Nginx "2026/…", journalctl "2026-…"),
 * so a stack trace stays under the line that logged it.
 */
function newestFirst(contents: string): string {
    const entries: string[][] = [];

    for (const line of contents.split('\n')) {
        if (entries.length === 0 || /^(\[\d|\d{4}[-/])/.test(line)) {
            entries.push([line]);
        } else {
            entries[entries.length - 1].push(line);
        }
    }

    return entries
        .reverse()
        .map((entry) => entry.join('\n'))
        .join('\n');
}

/* Daemons & scheduler ------------------------------------------------------ */

function Processes({
    site,
    daemons,
}: Readonly<{ site: SiteDetail; daemons: DaemonItem[] }>) {
    const form = useForm({
        command:
            site.type === 'laravel'
                ? 'php artisan queue:work --sleep=3 --tries=3 --max-time=3600'
                : '',
        processes: 1,
    });

    function add(event: FormEvent) {
        event.preventDefault();
        form.post(storeDaemon(site.id).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    const daemonTone = {
        running: 'ok',
        failed: 'bad',
    } as const;

    return (
        <div className="grid grid-cols-1 gap-4 xl:grid-cols-12">
            <Panel
                flush
                title="Background processes"
                description="Long-running commands such as queue workers, Horizon or Reverb. Supervisor keeps them running and they restart after every deploy."
                className={
                    site.type === 'laravel' ? 'xl:col-span-8' : 'xl:col-span-12'
                }
            >
                {daemons.length > 0 && (
                    <ul className="row-list border-b px-5 pb-1 text-[13.5px]">
                        {daemons.map((daemon) => (
                            <li key={daemon.id}>
                                <code className="min-w-0 flex-1 truncate font-mono text-xs">
                                    {daemon.command}
                                </code>
                                <span className="text-[12.5px] text-muted-foreground tabular-nums">
                                    ×{daemon.processes}
                                </span>
                                <Tag
                                    tone={
                                        daemonTone[
                                            daemon.status as keyof typeof daemonTone
                                        ] ?? 'muted'
                                    }
                                >
                                    {daemon.status}
                                </Tag>
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label={`Remove ${daemon.command}`}
                                    onClick={() =>
                                        router.delete(
                                            destroyDaemon({
                                                site: site.id,
                                                daemon: daemon.id,
                                            }).url,
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <Trash2 aria-hidden />
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
                <form
                    onSubmit={add}
                    className={cn(
                        'grid gap-3 px-5 pb-5 sm:grid-cols-[1fr_6rem_auto] sm:items-end',
                        daemons.length > 0 && 'pt-4',
                    )}
                >
                    <SettingField
                        label="Command"
                        htmlFor="command"
                        error={form.errors.command}
                    >
                        <Input
                            id="command"
                            value={form.data.command}
                            onChange={(e) =>
                                form.setData('command', e.target.value)
                            }
                            className="font-mono text-xs"
                        />
                    </SettingField>
                    <SettingField
                        label="Processes"
                        htmlFor="processes"
                        error={form.errors.processes}
                    >
                        <Input
                            id="processes"
                            type="number"
                            min={1}
                            max={20}
                            value={form.data.processes}
                            onChange={(e) =>
                                form.setData(
                                    'processes',
                                    Number(e.target.value),
                                )
                            }
                        />
                    </SettingField>
                    <Button
                        type="submit"
                        disabled={form.processing || form.data.command === ''}
                    >
                        <Plus aria-hidden />
                        Add
                    </Button>
                </form>
            </Panel>

            {site.type === 'laravel' && (
                <Panel
                    title="Scheduler"
                    action={
                        <Tag tone={site.scheduler ? 'ok' : 'muted'}>
                            {site.scheduler ? 'On' : 'Off'}
                        </Tag>
                    }
                    className="h-fit xl:col-span-4"
                >
                    <p className="text-[13px] text-muted-foreground">
                        Runs{' '}
                        <code className="font-mono text-xs">
                            php artisan schedule:run
                        </code>{' '}
                        every minute.
                    </p>
                    <Button
                        className="mt-4"
                        variant={site.scheduler ? 'outline' : 'default'}
                        onClick={() =>
                            router.put(
                                scheduler(site.id).url,
                                { enabled: !site.scheduler },
                                { preserveScroll: true },
                            )
                        }
                    >
                        {site.scheduler ? 'Turn off' : 'Turn on'}
                    </Button>
                </Panel>
            )}
        </div>
    );
}

/* Delete ------------------------------------------------------------------- */

type DnsCheck = {
    domain: string;
    server_ip: string;
    taken: boolean;
    status: 'here' | 'mixed' | 'proxied' | 'elsewhere' | 'none';
    a: string[];
    aaaa: string[];
    cname: string | null;
    others: string[];
};

/**
 * Moves the site to another domain. The domain's DNS is looked up first, so the
 * dialog can say whether visitors (and Let's Encrypt) will reach this server.
 */
function ChangeDomain({
    site,
    inHeader = false,
}: Readonly<{ site: SiteDetail; inHeader?: boolean }>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ domain: '' });
    const [check, setCheck] = useState<DnsCheck | null>(null);
    const [checking, setChecking] = useState(false);
    const [checkError, setCheckError] = useState<string | null>(null);
    const title = site.is_test_domain ? 'Go live' : 'Change domain';
    // A check only counts for the domain it was made for.
    const checked = check !== null && check.domain === form.data.domain;
    const ready = checked && check.status === 'here';

    async function runCheck() {
        setChecking(true);
        setCheckError(null);
        try {
            setCheck(
                await requestJson<DnsCheck>(
                    dnsCheck(site.id, { query: { domain: form.data.domain } })
                        .url,
                ),
            );
        } catch (e) {
            setCheck(null);
            setCheckError((e as Error).message);
        } finally {
            setChecking(false);
        }
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.reset();
                form.clearErrors();
                setCheck(null);
                setCheckError(null);
            }}
        >
            <DialogTrigger asChild>
                <Button
                    size={inHeader ? 'default' : 'sm'}
                    variant={
                        site.is_test_domain && !inHeader ? 'default' : 'outline'
                    }
                >
                    <Globe aria-hidden />
                    {title}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!checked) {
                            void runCheck();
                            return;
                        }
                        form.put(changeDomain(site.id).url, {
                            preserveScroll: true,
                            onSuccess: () => setOpen(false),
                        });
                    }}
                    className="space-y-4"
                >
                    <DialogHeader>
                        <DialogTitle>{title}</DialogTitle>
                        <DialogDescription>
                            Move this site from{' '}
                            <span className="font-mono">{site.domain}</span> to
                            its real domain. Files, database and releases stay
                            as they are
                            {site.type === 'wordpress'
                                ? ', and links inside WordPress are updated'
                                : site.type === 'laravel'
                                  ? ', and APP_URL is updated'
                                  : ''}
                            . The old domain stops working.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="new_domain">New domain</Label>
                        <Input
                            id="new_domain"
                            value={form.data.domain}
                            onChange={(e) =>
                                form.setData(
                                    'domain',
                                    e.target.value.toLowerCase().trim(),
                                )
                            }
                            placeholder="shop.example.com"
                            className="font-mono"
                            autoComplete="off"
                            autoFocus
                            required
                        />
                        {!checked && !checkError && (
                            <p className="text-[12.5px] text-muted-foreground">
                                Point its DNS A record to {site.server_ip}. The
                                panel checks it before moving the site.
                            </p>
                        )}
                        {checkError && <InputError message={checkError} />}
                        <InputError message={form.errors.domain} />
                    </div>

                    {checked && <DnsResult check={check} />}

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        {checked && (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => void runCheck()}
                                disabled={checking}
                            >
                                {checking ? (
                                    <Spinner />
                                ) : (
                                    <RotateCw aria-hidden />
                                )}
                                Check again
                            </Button>
                        )}
                        <Button
                            type="submit"
                            variant={!checked || ready ? 'default' : 'outline'}
                            disabled={
                                form.processing ||
                                checking ||
                                form.data.domain === '' ||
                                (checked && check.taken)
                            }
                        >
                            {(form.processing || (checking && !checked)) && (
                                <Spinner />
                            )}
                            {!checked
                                ? 'Check DNS'
                                : ready
                                  ? title
                                  : `${title} anyway`}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** What the domain's records mean, in words, with the records themselves. */
function DnsResult({ check }: Readonly<{ check: DnsCheck }>) {
    if (check.taken) {
        return (
            <Notice tone="bad" title="Another site already uses this domain">
                Move or delete that site first.
            </Notice>
        );
    }

    const records = (
        <dl className="mt-2 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 font-mono text-xs">
            {check.cname && (
                <>
                    <dt className="text-muted-foreground">CNAME</dt>
                    <dd className="break-all">{check.cname}</dd>
                </>
            )}
            <dt className="text-muted-foreground">A</dt>
            <dd className="break-all">
                {check.a.length ? check.a.join(', ') : 'none'}
            </dd>
            {check.aaaa.length > 0 && (
                <>
                    <dt className="text-muted-foreground">AAAA</dt>
                    <dd className="break-all">{check.aaaa.join(', ')}</dd>
                </>
            )}
        </dl>
    );

    const ipv6 =
        check.aaaa.length > 0 && check.status !== 'none' ? (
            <p className="mt-2">
                It also has IPv6 (AAAA) records. Let&apos;s Encrypt tries IPv6
                first, so they must reach this server too, or SSL fails. Remove
                them if the server has no IPv6.
            </p>
        ) : null;

    switch (check.status) {
        case 'here':
            return (
                <Notice
                    tone={check.aaaa.length ? 'warn' : 'good'}
                    title={`Points to this server (${check.server_ip})`}
                >
                    Visitors reach the site as soon as it moves, and SSL is
                    issued right away.
                    {ipv6}
                    {records}
                </Notice>
            );
        case 'mixed':
            return (
                <Notice tone="warn" title="Points here and somewhere else">
                    Some visitors would reach {check.others.join(', ')} instead,
                    and SSL can fail. Leave only {check.server_ip} in the A
                    records.
                    {ipv6}
                    {records}
                </Notice>
            );
        case 'proxied':
            return (
                <Notice tone="warn" title="Behind Cloudflare's proxy">
                    Its records show Cloudflare, not where Cloudflare sends
                    visitors. Make sure the A record in Cloudflare is{' '}
                    {check.server_ip}, and switch the proxy off (grey cloud)
                    until SSL is issued.
                    {records}
                </Notice>
            );
        case 'elsewhere':
            return (
                <Notice tone="bad" title="Points to another server">
                    Visitors still reach {check.others.join(', ')}. Change the A
                    record to {check.server_ip}. You can move the site now; it
                    is reached, and SSL issued, once the change has spread
                    (minutes to a few hours).
                    {ipv6}
                    {records}
                </Notice>
            );
        default:
            return (
                <Notice tone="bad" title="No DNS record yet">
                    Add an A record for {check.domain} pointing to{' '}
                    {check.server_ip} at your domain&apos;s DNS provider. You
                    can move the site now; SSL is issued once the record works.
                </Notice>
            );
    }
}

function Notice({
    tone,
    title,
    children,
}: Readonly<{
    tone: 'good' | 'warn' | 'bad';
    title: string;
    children: ReactNode;
}>) {
    const Icon = tone === 'good' ? Check : AlertTriangle;

    return (
        <div
            role="status"
            className={cn(
                'flex gap-2.5 rounded-[14px] px-3.5 py-3 text-[13px] text-foreground',
                tone === 'good' && 'bg-ok-tint',
                tone === 'warn' && 'bg-warn-tint',
                tone === 'bad' && 'bg-err-tint',
            )}
        >
            <Icon
                className={cn(
                    'mt-0.5 size-4 shrink-0',
                    tone === 'good' && 'text-ok',
                    tone === 'warn' && 'text-warn',
                    tone === 'bad' && 'text-err',
                )}
                aria-hidden
            />
            <div className="min-w-0">
                <p className="font-semibold">{title}</p>
                <div className="text-secondary-foreground">{children}</div>
            </div>
        </div>
    );
}

function DeleteSite({
    site,
    database,
}: Readonly<{ site: SiteDetail; database: Props['database'] }>) {
    const hasDatabase = database !== null;
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm_domain: '', delete_database: false });

    if (site.status === 'deleting' || site.status === 'creating') {
        return null;
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <Panel
                title="Delete site"
                description={`Removes everything the panel set up for it from ${site.server?.name ?? 'the server'}.`}
                action={
                    <DialogTrigger asChild>
                        <Button variant="outline" className="text-destructive">
                            <Trash2 aria-hidden />
                            Delete site
                        </Button>
                    </DialogTrigger>
                }
                className="mt-4 pb-1"
                bodyClassName="hidden"
            />
            <DialogContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.delete(destroy(site.id).url);
                    }}
                    className="space-y-4"
                >
                    <DialogHeader>
                        <DialogTitle>Delete {site.domain}?</DialogTitle>
                        <DialogDescription>
                            Everything the panel set up for it is removed from{' '}
                            {site.server?.name ?? 'the server'}. This cannot be
                            undone.
                        </DialogDescription>
                    </DialogHeader>
                    <ul className="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                        <li>
                            The whole folder{' '}
                            <code className="font-mono text-xs break-all">
                                /home/{site.system_user}
                            </code>
                            : the code, every release, uploads,{' '}
                            <code className="font-mono text-xs">.env</code> and
                            logs
                        </li>
                        <li>
                            The Linux user{' '}
                            <code className="font-mono text-xs">
                                {site.system_user}
                            </code>{' '}
                            and anything it is running
                        </li>
                        <li>
                            Its Nginx and{' '}
                            {site.type === 'node' ? 'app service' : 'PHP'}{' '}
                            configuration, Nginx logs, background processes,
                            scheduler and SSL certificate
                        </li>
                        <li>Its Redis user and Redis data, if it has them</li>
                    </ul>
                    {hasDatabase && (
                        <label className="flex items-start gap-3 text-sm">
                            <Checkbox
                                className="mt-0.5"
                                checked={form.data.delete_database}
                                onCheckedChange={(on) =>
                                    form.setData('delete_database', on === true)
                                }
                            />
                            <span>
                                Also delete the database{' '}
                                <code className="font-mono text-xs">
                                    {database?.name}
                                </code>{' '}
                                and all its data. Left unticked, it stays on the
                                server and on the Databases page.
                            </span>
                        </label>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="confirm_domain">
                            Type{' '}
                            <span className="font-mono">{site.domain}</span> to
                            confirm
                        </Label>
                        <Input
                            id="confirm_domain"
                            value={form.data.confirm_domain}
                            onChange={(e) =>
                                form.setData('confirm_domain', e.target.value)
                            }
                            autoComplete="off"
                        />
                        <InputError message={form.errors.confirm_domain} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={
                                form.processing ||
                                form.data.confirm_domain !== site.domain
                            }
                        >
                            {form.processing && <Spinner />}
                            Delete site
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/* Shared ------------------------------------------------------------------- */

function Row({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="grid grid-cols-[5.5rem_1fr] gap-3">
            <dt className="text-[12.5px] leading-5 text-muted-foreground">
                {label}
            </dt>
            <dd className="min-w-0">{children}</dd>
        </div>
    );
}

function SettingField({
    label,
    htmlFor,
    error,
    hint,
    children,
}: Readonly<{
    label: string;
    htmlFor: string;
    error?: string;
    hint?: string;
    children: ReactNode;
}>) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {hint && !error && (
                <p className="text-[12.5px] text-muted-foreground">{hint}</p>
            )}
            <InputError message={error} />
        </div>
    );
}

/** The foot of a form: whether anything is unsaved on the left, Discard and Save on the right. */
function SaveBar({
    dirty,
    processing,
    onDiscard,
    label,
}: Readonly<{
    dirty: boolean;
    processing: boolean;
    onDiscard: () => void;
    label: string;
}>) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
            <p
                className="text-[12.5px] text-muted-foreground"
                aria-live="polite"
            >
                {dirty ? 'Unsaved changes' : 'Everything is saved'}
            </p>
            <div className="flex items-center gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    onClick={onDiscard}
                    disabled={!dirty || processing}
                >
                    Discard
                </Button>
                <Button type="submit" disabled={processing || !dirty}>
                    {processing && <Spinner />}
                    {label}
                </Button>
            </div>
        </div>
    );
}

import { Form, Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    AlertTriangle,
    Check,
    Copy,
    ExternalLink,
    Eye,
    FileText,
    GitCommit,
    Globe,
    Lock,
    Plus,
    Rocket,
    RotateCcw,
    RotateCw,
    ShieldCheck,
    Terminal,
    Trash2,
    X,
} from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { useIsAdmin } from '@/hooks/use-is-admin';
import {
    DeploymentStatusBadge,
    SiteStatusBadge,
} from '@/components/status-badges';
import { TaskOutput, TaskProgress } from '@/components/task-progress';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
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
    rollback,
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

type Props = {
    site: SiteDetail;
    dns: { addresses: string[]; points_here: boolean };
    setup: TaskDetail | null;
    activeDeployment: TaskDetail | null;
    deployments: DeploymentItem[];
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

type Tab =
    | 'deployments'
    | 'settings'
    | 'environment'
    | 'processes'
    | 'commands'
    | 'logs';

export default function SiteShow(props: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const {
        site,
        setup: setupTask,
        activeDeployment,
        deployments,
        recentTasks,
    } = props;
    const [tab, setTab] = useState<Tab>('deployments');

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

    const tabs: [Tab, string][] = [
        ['deployments', site.uses_releases ? 'Deployments' : 'Activity'],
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
                  ],
              ] as [Tab, string][])
            : []),
        ['commands', 'Commands'],
        ['logs', 'Logs'],
    ];

    return (
        <>
            <Head title={site.domain} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Header site={site} />

                {setupTask && site.status !== 'active' && (
                    <SetupProgress site={site} task={setupTask} />
                )}

                {site.status === 'active' && (
                    <>
                        {activeDeployment && (
                            <section className="space-y-3">
                                <div className="flex items-baseline justify-between gap-2">
                                    <h2 className="font-medium">
                                        {activeDeployment.name}
                                    </h2>
                                    <Link
                                        href={showTask(activeDeployment.id)}
                                        className="text-sm text-muted-foreground underline underline-offset-2"
                                    >
                                        Task #{activeDeployment.id}
                                    </Link>
                                </div>
                                <TaskProgress task={activeDeployment} />
                            </section>
                        )}

                        <Overview {...props} />

                        <nav
                            className="flex gap-1 overflow-x-auto overflow-y-hidden border-b"
                            aria-label="Site sections"
                        >
                            {tabs.map(([value, label]) => (
                                <button
                                    key={value}
                                    type="button"
                                    onClick={() => setTab(value)}
                                    aria-current={
                                        tab === value ? 'page' : undefined
                                    }
                                    className={cn(
                                        '-mb-px border-b-2 px-3 py-2 text-sm whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                        tab === value
                                            ? 'border-primary font-medium'
                                            : 'border-transparent text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {label}
                                </button>
                            ))}
                        </nav>

                        {tab === 'deployments' && (
                            <Deployments
                                site={site}
                                deployments={deployments}
                                recentTasks={recentTasks}
                            />
                        )}
                        {tab === 'settings' && <Settings site={site} />}
                        {tab === 'environment' && <Environment site={site} />}
                        {tab === 'commands' && (
                            <Commands
                                site={site}
                                commands={props.commands}
                                latest={props.latestCommand}
                            />
                        )}
                        {tab === 'logs' && <Logs site={site} />}
                        {tab === 'processes' && (
                            <Processes site={site} daemons={props.daemons} />
                        )}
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
    return (
        <header className="flex flex-wrap items-start justify-between gap-4">
            <div className="min-w-0 space-y-1.5">
                <div className="flex flex-wrap items-center gap-3">
                    <h1 className="truncate text-xl font-semibold tracking-tight">
                        {site.domain}
                    </h1>
                    <SiteStatusBadge status={site.status} />
                    {site.is_test_domain && (
                        <Badge variant="outline">Test domain</Badge>
                    )}
                </div>
                <p className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground">
                    <span>
                        {site.type_label}
                        {site.php_version && ` · PHP ${site.php_version}`}
                    </span>
                    {site.server && (
                        <Link
                            href={showServer(site.server.id)}
                            className="hover:underline"
                        >
                            {site.server.name}
                        </Link>
                    )}
                    {site.repository && (
                        <a
                            href={`https://github.com/${site.repository}`}
                            target="_blank"
                            rel="noreferrer"
                            className="font-mono hover:underline"
                        >
                            {site.repository}@{site.branch}
                        </a>
                    )}
                </p>
            </div>
            <div className="flex gap-2">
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
                            <Button type="submit" disabled={processing}>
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
            </div>
        </header>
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
                <Alert variant="destructive">
                    <X aria-hidden />
                    <AlertTitle>Setup stopped</AlertTitle>
                    <AlertDescription>
                        <p>{task.error}</p>
                        <p>
                            The reason is usually at the end of the output
                            below. Change what caused it here, then try again.
                            Finished steps pass quickly.
                        </p>
                        <div className="mt-2 flex flex-wrap gap-2">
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
                    </AlertDescription>
                </Alert>
            ) : (
                <div>
                    <h2 className="font-medium">Setting up {site.domain}</h2>
                    <p className="text-sm text-muted-foreground">
                        Creating the site, its database and environment, then
                        deploying it. You can leave this page.
                    </p>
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
    const { site, dns, database } = props;
    const [shown, setShown] = useState<string | null>(null);
    const [copied, copy] = useClipboard();
    // Where the code that is served lives: the live release, or the WordPress install.
    const liveFolder = site.uses_releases
        ? `${site.root_path}/current`
        : site.type === 'wordpress'
          ? `${site.root_path}/public`
          : site.root_path;
    const sshLogin = `ssh ${site.system_user}@${site.server_ip}`;

    async function revealWordPress() {
        const response = await fetch(wordpressPassword(site.id).url, {
            headers: { Accept: 'application/json' },
        });
        setShown((await response.json()).password);
    }

    return (
        <div className="grid gap-4 lg:grid-cols-3">
            <Panel title="Domain & SSL">
                <dl className="space-y-2 text-sm">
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
                        ) : dns.points_here ? (
                            <span className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400">
                                <Check className="size-4" aria-hidden /> Points
                                to this server
                            </span>
                        ) : (
                            <span className="text-muted-foreground">
                                {dns.addresses.length > 0
                                    ? `Points to ${dns.addresses.join(', ')}`
                                    : 'Not set up yet'}
                                . Add an A record for {site.server_ip}.
                            </span>
                        )}
                    </Row>
                    <Row label="HTTPS">
                        {site.ssl_status === 'issued' ? (
                            <span className="inline-flex items-center gap-1 text-emerald-700 dark:text-emerald-400">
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
                            <span className="text-emerald-700 dark:text-emerald-400">
                                Up
                                <span className="text-muted-foreground">
                                    {site.uptime.response_ms !== null &&
                                        `, answered in ${site.uptime.response_ms} ms`}
                                    , {timeAgo(site.uptime.checked_at)}
                                </span>
                            </span>
                        ) : (
                            <span className="text-red-600 dark:text-red-400">
                                Down: {site.uptime.error}{' '}
                                <span className="text-muted-foreground">
                                    ({timeAgo(site.uptime.checked_at)})
                                </span>
                            </span>
                        )}
                    </Row>
                </dl>
                <div className="mt-3 flex flex-wrap gap-2">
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
                                        disabled={
                                            processing || !dns.points_here
                                        }
                                        title={
                                            dns.points_here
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
                    {site.status === 'active' && <ChangeDomain site={site} />}
                </div>
            </Panel>

            <Panel title="Live release">
                <dl className="space-y-2 text-sm">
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
                                className="shrink-0 text-muted-foreground hover:text-foreground"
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
                                className="shrink-0 text-muted-foreground hover:text-foreground"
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
                            className="block text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground"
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
            >
                {site.type === 'wordpress' && (
                    <dl className="mb-3 space-y-2 text-sm">
                        <Row label="Admin">
                            <a
                                href={`${site.url}/wp-admin/`}
                                target="_blank"
                                rel="noreferrer"
                                className="underline underline-offset-2"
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
                                    className="inline-flex items-center gap-1 underline underline-offset-2"
                                >
                                    <Eye className="size-3.5" aria-hidden />{' '}
                                    Show
                                </button>
                            )}
                        </Row>
                    </dl>
                )}
                {database ? (
                    <dl className="space-y-2 text-sm">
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
                                        className="underline underline-offset-2"
                                    >
                                        Browse data
                                    </Link>
                                )}
                                <Link
                                    href={databasesIndex()}
                                    className="underline underline-offset-2"
                                >
                                    Credentials and password
                                </Link>
                            </span>
                        </Row>
                    </dl>
                ) : (
                    <p className="text-sm text-muted-foreground">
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
                <p className="mb-3 text-sm text-muted-foreground">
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
            <dl className="space-y-2 text-sm">
                <Row label="Redis">
                    <span className="inline-flex flex-wrap items-center gap-2">
                        <span className="font-mono text-xs">
                            {redis.username}
                        </span>
                        {redis.status !== 'active' && (
                            <Badge
                                variant={
                                    redis.status === 'failed'
                                        ? 'destructive'
                                        : 'secondary'
                                }
                            >
                                {busy && <Spinner />}
                                {redis.status === 'creating'
                                    ? 'Setting up'
                                    : redis.status === 'removing'
                                      ? 'Removing'
                                      : 'Failed'}
                            </Badge>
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
                            className="inline-flex items-center gap-1 underline underline-offset-2"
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
                    <Alert>
                        <AlertTriangle aria-hidden />
                        <AlertTitle>
                            First site with Redis on {site.server?.name}
                        </AlertTitle>
                        <AlertDescription>
                            Redis on this server will require a username and
                            password from now on. Anything that connects without
                            one loses access, such as an app set up outside the
                            panel.
                        </AlertDescription>
                    </Alert>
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

const triggerLabels: Record<DeploymentItem['trigger'], string> = {
    create: 'First deploy',
    manual: 'Deploy button',
    push: 'Push',
    rollback: 'Rollback',
    hook: 'Deploy hook',
};

function Deployments({
    site,
    deployments,
    recentTasks,
}: Readonly<{
    site: SiteDetail;
    deployments: DeploymentItem[];
    recentTasks: TaskSummary[];
}>) {
    if (!site.uses_releases) {
        return (
            <TaskList
                tasks={recentTasks}
                empty="Nothing has run for this site yet."
            />
        );
    }

    if (deployments.length === 0) {
        return (
            <p className="text-sm text-muted-foreground">No deployments yet.</p>
        );
    }

    return (
        <div className="space-y-6">
            <ul className="divide-y rounded-xl border">
                {deployments.map((d) => (
                    <li
                        key={d.id}
                        className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-sm"
                    >
                        <GitCommit
                            className="size-4 shrink-0 text-muted-foreground"
                            aria-hidden
                        />
                        <div className="min-w-0 flex-1">
                            <p className="truncate">
                                {d.commit_sha && (
                                    <span className="mr-2 font-mono text-xs text-muted-foreground">
                                        {d.commit_sha.slice(0, 7)}
                                    </span>
                                )}
                                {d.commit_message ?? (
                                    <span className="text-muted-foreground">
                                        Latest commit on {site.branch}
                                    </span>
                                )}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {triggerLabels[d.trigger]}
                                {d.user && ` by ${d.user}`}
                                {d.commit_author &&
                                    !d.user &&
                                    ` · ${d.commit_author}`}
                                {' · '}
                                {timeAgo(d.created_at)}
                                {d.finished_at &&
                                    ` · took ${duration(d.started_at, d.finished_at)}`}
                            </p>
                            {d.note &&
                                (d.status === 'waiting' ||
                                    d.status === 'skipped') && (
                                    <p className="text-xs text-muted-foreground">
                                        {d.note}
                                    </p>
                                )}
                        </div>
                        {d.live && (
                            <span className="rounded-full bg-emerald-500/10 px-2 py-0.5 text-xs font-medium text-emerald-700 dark:text-emerald-300">
                                Live
                            </span>
                        )}
                        <DeploymentStatusBadge status={d.status} />
                        <div className="flex items-center gap-1">
                            {d.task_id && (
                                <Button asChild variant="ghost" size="sm">
                                    <Link href={showTask(d.task_id)}>Log</Link>
                                </Button>
                            )}
                            {d.can_rollback && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => {
                                        if (
                                            window.confirm(
                                                `Switch ${site.domain} back to this release? Nothing is rebuilt; database changes are not undone.`,
                                            )
                                        ) {
                                            router.post(
                                                rollback({
                                                    site: site.id,
                                                    deployment: d.id,
                                                }).url,
                                                {},
                                                { preserveScroll: true },
                                            );
                                        }
                                    }}
                                >
                                    <RotateCcw aria-hidden />
                                    Roll back
                                </Button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
            <div>
                <h3 className="mb-2 text-sm font-medium">Other activity</h3>
                <TaskList
                    tasks={recentTasks.filter(
                        (t) =>
                            !t.name.startsWith('Deploy') &&
                            !t.name.startsWith('Roll back'),
                    )}
                    empty="None yet."
                />
            </div>
        </div>
    );
}

function TaskList({
    tasks,
    empty,
}: Readonly<{ tasks: TaskSummary[]; empty: string }>) {
    if (tasks.length === 0) {
        return <p className="text-sm text-muted-foreground">{empty}</p>;
    }

    return (
        <ul className="divide-y rounded-xl border text-sm">
            {tasks.map((task) => (
                <li
                    key={task.id}
                    className="flex items-center justify-between gap-3 px-4 py-2.5"
                >
                    <Link
                        href={showTask(task.id)}
                        className="truncate hover:underline"
                    >
                        {task.name}
                    </Link>
                    <span className="flex shrink-0 items-center gap-3 text-muted-foreground">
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
        php_version: site.php_version ?? '',
        web_directory: site.web_directory,
        spa_fallback: site.spa_fallback,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            aliases: data.aliases.split(/[\s,]+/).filter(Boolean),
            php_version: data.php_version || null,
        }));
        form.put(settings(site.id).url, {
            preserveScroll: true,
            onSuccess: onSaved,
        });
    }

    const phpChanged =
        site.php_version !== null && form.data.php_version !== site.php_version;

    return (
        <form onSubmit={submit} className="max-w-2xl space-y-5">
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
            {phpChanged && site.status === 'active' && (
                <p className="flex items-center gap-2 text-sm text-amber-700 dark:text-amber-400">
                    <AlertTriangle className="size-4" aria-hidden /> Changing
                    PHP sets the site up again and redeploys it.
                </p>
            )}
            {site.repository && site.via_github_app && (
                <label className="flex items-center gap-3 text-sm">
                    <Checkbox
                        checked={form.data.auto_deploy}
                        onCheckedChange={(on) =>
                            form.setData('auto_deploy', on === true)
                        }
                    />
                    Deploy on every push to{' '}
                    <span className="font-mono">{form.data.branch}</span>
                </label>
            )}
            {site.repository && site.via_github_app && (
                <div className="space-y-1">
                    <label className="flex items-center gap-3 text-sm">
                        <Checkbox
                            checked={form.data.wait_for_checks}
                            disabled={!form.data.auto_deploy}
                            onCheckedChange={(on) =>
                                form.setData('wait_for_checks', on === true)
                            }
                        />
                        Wait for GitHub checks to pass before deploying a push
                    </label>
                    <p className="pl-7 text-sm text-muted-foreground">
                        A push is deployed once its GitHub Actions or other CI
                        checks pass, and skipped if any fail. A repository with
                        no checks deploys after two minutes.
                    </p>
                </div>
            )}
            {site.type === 'static' && (
                <label className="flex items-center gap-3 text-sm">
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
                        className="min-h-40 font-mono text-xs"
                        spellCheck={false}
                    />
                </SettingField>
            )}
            <Button type="submit" disabled={form.processing || !form.isDirty}>
                {form.processing && <Spinner />}
                Save settings
            </Button>
            {site.repository && site.via_github_app && (
                <AutoDeployStatus site={site} />
            )}
            {site.repository && <DeployHook site={site} />}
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
                    <h3 className="text-sm font-medium">Auto-deploy check</h3>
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

function DeployHook({ site }: Readonly<{ site: SiteDetail }>) {
    const [copied, copy] = useClipboard();
    const url = site.deploy_hook_url;

    return (
        <section className="space-y-3 border-t pt-5">
            <div>
                <h3 className="text-sm font-medium">Deploy hook</h3>
                <p className="text-sm text-muted-foreground">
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
                    <pre className="overflow-x-auto rounded-md bg-muted p-3 text-xs">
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
            { contents: contents ?? '' },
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
        return <p className="text-sm text-destructive">{error}</p>;
    }

    if (contents === null) {
        return (
            <p className="flex items-center gap-2 text-sm text-muted-foreground">
                <Spinner /> Reading .env from the server…
            </p>
        );
    }

    const notLive = site.status !== 'active';

    // The setup writes .env (from .env.example, plus the database and app key)
    // once it has the code. Saving one before that would make it skip those values.
    if (notLive && original.trim() === '') {
        return (
            <p className="text-sm text-muted-foreground">
                The setup stopped before it created the{' '}
                <code className="font-mono text-xs">.env</code> file, so there
                is nothing to edit yet.
            </p>
        );
    }

    return (
        <form onSubmit={save} className="space-y-3">
            {!notLive && (
                <p className="text-sm text-muted-foreground">
                    The site&apos;s{' '}
                    <code className="font-mono text-xs">.env</code>, read live
                    from the server. It is shared by every release.
                    {site.type === 'laravel'
                        ? ' Saving re-caches the configuration.'
                        : ' Saving restarts the app.'}
                </p>
            )}
            <Label htmlFor="env" className="sr-only">
                Environment file
            </Label>
            <Textarea
                id="env"
                value={contents}
                onChange={(e) => setContents(e.target.value)}
                className="min-h-96 font-mono text-xs"
                spellCheck={false}
            />
            <Button type="submit" disabled={saving || contents === original}>
                {saving && <Spinner />}
                Save .env
            </Button>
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
        <div className="space-y-6">
            <form onSubmit={submit} className="space-y-2">
                <Label htmlFor="command">Command</Label>
                <p className="text-sm text-muted-foreground">
                    Runs as{' '}
                    <code className="font-mono text-xs">
                        {site.system_user}
                    </code>{' '}
                    in{' '}
                    <code className="font-mono text-xs">
                        {site.root_path}
                        {where && `/${where}`}
                    </code>
                    , with the site&apos;s PHP and Node.js. It waits for a
                    running deploy to finish first, and stops after 15 minutes.
                </p>
                <div className="flex gap-2">
                    <Input
                        id="command"
                        value={form.data.command}
                        onChange={(e) =>
                            form.setData('command', e.target.value)
                        }
                        placeholder={
                            suggestedCommands[site.type]?.[0] ?? 'ls -la'
                        }
                        className="font-mono text-sm"
                        autoComplete="off"
                        spellCheck={false}
                    />
                    <Button
                        type="submit"
                        disabled={
                            form.processing || form.data.command.trim() === ''
                        }
                    >
                        {form.processing && <Spinner />}
                        Run
                    </Button>
                </div>
                <InputError message={form.errors.command} />
                <div className="flex flex-wrap gap-1.5">
                    {(suggestedCommands[site.type] ?? []).map((command) => (
                        <button
                            key={command}
                            type="button"
                            onClick={() => form.setData('command', command)}
                            className="rounded-md border px-2 py-0.5 font-mono text-xs text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {command}
                        </button>
                    ))}
                </div>
            </form>

            {latest && (
                <section className="space-y-3">
                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <h2 className="flex min-w-0 items-center gap-2 font-medium">
                            <code className="truncate font-mono text-sm">
                                {latest.command}
                            </code>
                            <TaskStatusBadge status={latest.status} />
                        </h2>
                        <Link
                            href={showTask(latest.id)}
                            className="text-sm text-muted-foreground underline underline-offset-2"
                        >
                            Task #{latest.id}
                        </Link>
                    </div>
                    <TaskOutput text={latest.output} live={running} />
                </section>
            )}

            {commands.length > 1 && (
                <section className="space-y-2">
                    <h2 className="text-sm font-medium">Earlier commands</h2>
                    <ul className="divide-y rounded-xl border">
                        {commands.slice(1).map((item) => (
                            <li
                                key={item.id}
                                className="flex items-center gap-3 px-4 py-2.5 text-sm"
                            >
                                <code className="min-w-0 flex-1 truncate font-mono text-xs">
                                    {item.command}
                                </code>
                                <TaskStatusBadge status={item.status} />
                                <span className="hidden text-xs text-muted-foreground sm:inline">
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
                                    className="text-xs text-muted-foreground underline underline-offset-2"
                                >
                                    Output
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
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
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div
                    className="inline-flex rounded-lg border p-0.5"
                    role="group"
                    aria-label="Log"
                >
                    {site.log_sources.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            onClick={() => setSource(item.key)}
                            aria-pressed={source === item.key}
                            className={cn(
                                'rounded-md px-3 py-1 text-sm transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                source === item.key
                                    ? 'bg-muted font-medium'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            {item.label}
                        </button>
                    ))}
                </div>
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
            </div>

            {error ? (
                <p className="text-sm text-destructive">{error}</p>
            ) : log === null || log.source !== source ? (
                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                    <Spinner /> Reading the log from the server…
                </p>
            ) : !log.exists ? (
                <p className="text-sm text-muted-foreground">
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
                        <Alert variant="destructive">
                            <AlertTitle>
                                Latest error, {log.latest_error.at}
                            </AlertTitle>
                            <AlertDescription>
                                <ol className="space-y-1 font-mono text-xs break-all">
                                    {log.latest_error.messages.map(
                                        (message) => (
                                            <li key={message}>{message}</li>
                                        ),
                                    )}
                                </ol>
                                {log.latest_error.messages.length > 1 && (
                                    <p className="mt-2 text-xs">
                                        Logged together, in this order. The
                                        first is usually the cause.
                                    </p>
                                )}
                            </AlertDescription>
                        </Alert>
                    )}
                    <p className="text-sm text-muted-foreground">
                        The last 300 lines of{' '}
                        <code className="font-mono text-xs">{log.path}</code>,
                        newest first.
                    </p>
                    {log.contents === '' ? (
                        <p className="text-sm text-muted-foreground">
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
        </div>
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

    return (
        <div className="max-w-3xl space-y-8">
            {site.type === 'laravel' && (
                <section className="flex flex-wrap items-center justify-between gap-4 rounded-xl border p-4">
                    <div>
                        <h3 className="font-medium">Scheduler</h3>
                        <p className="text-sm text-muted-foreground">
                            Runs{' '}
                            <code className="font-mono text-xs">
                                php artisan schedule:run
                            </code>{' '}
                            every minute.
                        </p>
                    </div>
                    <Button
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
                </section>
            )}

            <section className="space-y-3">
                <div>
                    <h3 className="font-medium">Background processes</h3>
                    <p className="text-sm text-muted-foreground">
                        Long-running commands such as queue workers, Horizon or
                        Reverb. Supervisor keeps them running and they restart
                        after every deploy.
                    </p>
                </div>
                {daemons.length > 0 && (
                    <ul className="divide-y rounded-xl border text-sm">
                        {daemons.map((daemon) => (
                            <li
                                key={daemon.id}
                                className="flex items-center gap-3 px-4 py-2.5"
                            >
                                <code className="min-w-0 flex-1 truncate font-mono text-xs">
                                    {daemon.command}
                                </code>
                                <span className="text-muted-foreground">
                                    ×{daemon.processes}
                                </span>
                                <span
                                    className={cn(
                                        'text-xs',
                                        daemon.status === 'running'
                                            ? 'text-emerald-700 dark:text-emerald-400'
                                            : daemon.status === 'failed'
                                              ? 'text-destructive'
                                              : 'text-muted-foreground',
                                    )}
                                >
                                    {daemon.status}
                                </span>
                                <Button
                                    variant="ghost"
                                    size="sm"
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
                    className="grid gap-3 sm:grid-cols-[1fr_6rem_auto] sm:items-end"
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
            </section>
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
                            <p className="text-sm text-muted-foreground">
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
                'flex gap-2.5 rounded-lg border px-3 py-2.5 text-sm',
                tone === 'good' &&
                    'border-emerald-500/30 bg-emerald-500/10 text-emerald-900 dark:text-emerald-200',
                tone === 'warn' &&
                    'border-amber-500/30 bg-amber-500/10 text-amber-900 dark:text-amber-200',
                tone === 'bad' &&
                    'border-red-500/30 bg-red-500/10 text-red-900 dark:text-red-200',
            )}
        >
            <Icon className="mt-0.5 size-4 shrink-0" aria-hidden />
            <div className="min-w-0">
                <p className="font-medium">{title}</p>
                <div className="opacity-90">{children}</div>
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
            <div className="mt-6 flex justify-end border-t pt-6">
                <DialogTrigger asChild>
                    <Button variant="ghost" className="text-destructive">
                        <Trash2 aria-hidden />
                        Delete site
                    </Button>
                </DialogTrigger>
            </div>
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

function Panel({
    title,
    children,
}: Readonly<{ title: string; children: ReactNode }>) {
    return (
        <section className="rounded-xl border p-4">
            <h2 className="mb-3 text-sm font-medium">{title}</h2>
            {children}
        </section>
    );
}

function Row({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="grid grid-cols-[5.5rem_1fr] gap-3">
            <dt className="text-muted-foreground">{label}</dt>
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
                <p className="text-sm text-muted-foreground">{hint}</p>
            )}
            <InputError message={error} />
        </div>
    );
}

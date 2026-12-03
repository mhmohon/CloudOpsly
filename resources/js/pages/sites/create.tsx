import { Head, Link, useForm } from '@inertiajs/react';
import {
    ChevronRight,
    FolderGit2,
    KeyRound,
    Rocket,
    Server,
    Sparkles,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { EmptyState } from '@/components/kit/empty-state';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { Segmented } from '@/components/kit/segmented';
import { DeployKeySetup } from '@/components/deploy-key-setup';
import type { DeployKeyAccess } from '@/components/deploy-key-setup';
import type { Installation } from '@/components/repository-picker';
import { RepositoryPicker } from '@/components/repository-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useMagnetic } from '@/hooks/use-magnetic';
import { cn, firstError } from '@/lib/utils';
import { inspect } from '@/routes/github';
import { create as createServer } from '@/routes/servers';
import { create, index, store } from '@/routes/sites';
import type { SiteTypeValue } from '@/types';

type ServerOption = {
    id: number;
    name: string;
    ip_address: string;
    php: string[];
    node: boolean;
    node_versions: string[];
    default_node: string | null;
    redis: boolean;
    databases: string[];
};

type Inspection = {
    type: SiteTypeValue | null;
    branch: string;
    branches: string[];
    php_minimum: string | null;
    web_directory: string;
    deploy_script: string;
    database: string | null;
    wordpress_target: string | null;
    reason: string;
    private: boolean;
};

type Props = {
    servers: ServerOption[];
    selectedServer: number | null;
    github: {
        configured: boolean;
        installations: Installation[];
    };
    types: {
        value: SiteTypeValue;
        label: string;
        web_directory: string;
        deploy_script: string;
    }[];
};

/** The newest PHP on the server that meets the repository's minimum. */
function pickPhp(available: string[], minimum: string | null): string {
    const fits = available.filter(
        (v) =>
            !minimum ||
            v.localeCompare(minimum, undefined, { numeric: true }) >= 0,
    );

    return (fits.length > 0 ? fits : available).at(-1) ?? '';
}

export default function SitesCreate({
    servers,
    selectedServer,
    github,
    types,
}: Readonly<Props>) {
    const [source, setSource] = useState<'github' | 'wordpress'>('github');
    const [inspecting, setInspecting] = useState<string | null>(null);
    const [inspection, setInspection] = useState<Inspection | null>(null);
    const [inspectError, setInspectError] = useState<string | null>(null);
    // A repository the GitHub App could not read, which a deploy key might.
    const [unreadable, setUnreadable] = useState<string | null>(null);
    const [keyFor, setKeyFor] = useState<string | null>(null);
    const cta = useMagnetic<HTMLButtonElement>();

    const initialServer =
        servers.find((s) => s.id === selectedServer) ?? servers[0];

    const form = useForm({
        server_id: initialServer?.id ?? 0,
        type: 'laravel' as SiteTypeValue,
        domain: '',
        domain_mode: 'live' as 'live' | 'test',
        test_label: '',
        aliases: '',
        repository: '',
        installation_id: null as number | null,
        deploy_key_id: null as string | null,
        branch: '',
        php_version: pickPhp(initialServer?.php ?? [], null),
        node_version: initialServer?.default_node ?? '',
        web_directory: 'public',
        deploy_script:
            types.find((t) => t.value === 'laravel')?.deploy_script ?? '',
        database: '',
        // Null follows the type: on for Laravel, off for the rest.
        redis: null as boolean | null,
        auto_deploy: true,
        spa_fallback: false,
        wordpress_target: null as string | null,
        wordpress: { title: '', user: '', email: '' },
    });
    const { data, setData, errors, processing } = form;
    const server = servers.find((s) => s.id === data.server_id);
    const redisOffered = server?.redis === true && data.type !== 'static';
    const useRedis = redisOffered && (data.redis ?? data.type === 'laravel');

    async function choose(repository: string, installationId: number | null) {
        setInspecting(repository);
        setInspectError(null);
        setInspection(null);
        setUnreadable(null);
        setKeyFor(null);

        try {
            const response = await fetch(
                inspect({
                    query: {
                        repository,
                        ...(installationId
                            ? { installation_id: installationId }
                            : {}),
                    },
                }).url,
                { headers: { Accept: 'application/json' } },
            );
            const body = await response.json();

            if (!response.ok) {
                throw new Error(
                    body.message ?? 'Could not read the repository.',
                );
            }

            const result = body as Inspection;
            const type = result.type ?? 'php';
            const defaults = types.find((t) => t.value === type);

            setInspection(result);
            form.setData((current) => ({
                ...current,
                repository,
                installation_id: installationId,
                deploy_key_id: null,
                type,
                branch: result.branch,
                php_version: pickPhp(server?.php ?? [], result.php_minimum),
                web_directory: result.type
                    ? result.web_directory
                    : (defaults?.web_directory ?? ''),
                deploy_script:
                    result.deploy_script || (defaults?.deploy_script ?? ''),
                database:
                    result.database &&
                    server?.databases.includes(result.database)
                        ? result.database
                        : '',
                wordpress_target: result.wordpress_target,
                domain: current.domain || '',
            }));
        } catch (error) {
            setInspectError(
                error instanceof Error
                    ? error.message
                    : 'Could not read the repository.',
            );

            if (installationId === null) {
                setUnreadable(repository);
            }
        } finally {
            setInspecting(null);
        }
    }

    /** The deploy key works: the repository is chosen, though the panel could not look inside it. */
    function applyDeployKey(repository: string, access: DeployKeyAccess) {
        const defaults = types.find((t) => t.value === data.type);

        setKeyFor(null);
        setUnreadable(null);
        setInspectError(null);
        setInspection({
            type: null,
            branch: access.defaultBranch ?? access.branches[0],
            branches: access.branches,
            php_minimum: null,
            web_directory: defaults?.web_directory ?? '',
            deploy_script: defaults?.deploy_script ?? '',
            database: null,
            wordpress_target: null,
            reason: 'The server can read it with the deploy key. The panel can’t look inside it, so choose what kind of site it is below.',
            private: true,
        });
        setData((current) => ({
            ...current,
            repository,
            installation_id: null,
            deploy_key_id: access.keyId,
            branch: access.defaultBranch ?? access.branches[0] ?? '',
            auto_deploy: false,
        }));
    }

    function changeType(type: SiteTypeValue) {
        const defaults = types.find((t) => t.value === type);
        setData((current) => ({
            ...current,
            type,
            web_directory: defaults?.web_directory ?? '',
            deploy_script: defaults?.deploy_script ?? '',
        }));
    }

    function switchSource(next: 'github' | 'wordpress') {
        setSource(next);
        form.clearErrors();

        if (next === 'wordpress') {
            setData((current) => ({
                ...current,
                type: 'wordpress',
                repository: '',
                installation_id: null,
                branch: '',
                wordpress_target: null,
                web_directory: '',
                php_version: pickPhp(server?.php ?? [], null),
            }));
        } else {
            changeType('laravel');
        }
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((current) => ({
            ...current,
            aliases: current.aliases,
            repository: current.repository || null,
            // Pushes reach the panel only through the GitHub App.
            auto_deploy:
                current.installation_id !== null && current.auto_deploy,
            database:
                current.type === 'wordpress'
                    ? 'mysql'
                    : current.database || null,
            redis: useRedis,
        }));
        form.post(store().url, { preserveScroll: true });
    }

    if (servers.length === 0) {
        return (
            <>
                <Head title="New site" />
                <div className="mx-auto flex w-full max-w-3xl flex-col gap-4">
                    <PageHeader title="New site" />
                    <EmptyState
                        icon={Server}
                        title="Connect a server first"
                        action={
                            <Button asChild>
                                <Link href={createServer()}>
                                    Connect a server
                                </Link>
                            </Button>
                        }
                    >
                        Sites run on servers the panel has set up. Connect one,
                        wait for it to be ready, then come back.
                    </EmptyState>
                </div>
            </>
        );
    }

    const ready =
        source === 'wordpress' ||
        (data.repository !== '' && inspection !== null);
    const isWordPress = data.type === 'wordpress';
    const usesPhp = ['laravel', 'php', 'wordpress'].includes(data.type);

    return (
        <>
            <Head title="New site" />
            <form
                onSubmit={submit}
                className="mx-auto flex w-full max-w-3xl flex-col gap-4"
            >
                <PageHeader
                    title="New site"
                    description="Pick a repository and a domain. The panel creates the site, its database and environment file, deploys it, and keeps deploying every push."
                    className="mb-1"
                />

                <div
                    role="radiogroup"
                    aria-label="Source"
                    className="grid grid-cols-1 gap-3 sm:grid-cols-2"
                >
                    {(
                        [
                            [
                                'github',
                                'Deploy from Git',
                                'Any repository on GitHub, public or connected.',
                                FolderGit2,
                            ],
                            [
                                'wordpress',
                                'New WordPress',
                                'A fresh WordPress install with its own database.',
                                Sparkles,
                            ],
                        ] as const
                    ).map(([value, label, detail, Icon]) => (
                        <ChoiceCard
                            key={value}
                            checked={source === value}
                            onSelect={() => switchSource(value)}
                            icon={Icon}
                            label={label}
                            detail={detail}
                        />
                    ))}
                </div>

                <Panel title="Server" description="Where the site runs.">
                    <Field
                        label="Server"
                        htmlFor="server_id"
                        error={errors.server_id}
                    >
                        <NativeSelect
                            id="server_id"
                            value={data.server_id}
                            onChange={(e) => {
                                const next = servers.find(
                                    (s) => s.id === Number(e.target.value),
                                );
                                setData((current) => ({
                                    ...current,
                                    server_id: Number(e.target.value),
                                    php_version: pickPhp(
                                        next?.php ?? [],
                                        inspection?.php_minimum ?? null,
                                    ),
                                    node_version: next?.default_node ?? '',
                                    database: next?.databases.includes(
                                        current.database,
                                    )
                                        ? current.database
                                        : '',
                                }));
                            }}
                        >
                            {servers.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name} ({option.ip_address})
                                </option>
                            ))}
                        </NativeSelect>
                    </Field>
                </Panel>

                {source === 'github' && (
                    <section className="space-y-3">
                        <RepositoryPicker
                            configured={github.configured}
                            installations={github.installations}
                            selected={
                                inspection && data.repository
                                    ? {
                                          full_name: data.repository,
                                          private: inspection.private,
                                          branch: data.branch,
                                      }
                                    : null
                            }
                            inspecting={inspecting}
                            onChoose={choose}
                            onChange={() => {
                                setInspection(null);
                                setInspectError(null);
                                setUnreadable(null);
                                setKeyFor(null);
                                setData((current) => ({
                                    ...current,
                                    repository: '',
                                    installation_id: null,
                                    deploy_key_id: null,
                                    branch: '',
                                }));
                            }}
                        />
                        {inspectError && !keyFor && (
                            <div
                                className="space-y-2.5 rounded-[11px] bg-err-tint px-3.5 py-2.5 text-[13px] text-err"
                                role="alert"
                            >
                                <p>{inspectError}</p>
                                {unreadable && (
                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-2 text-foreground">
                                        <span>
                                            Private, and on an account the
                                            GitHub App isn&rsquo;t on?
                                        </span>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() =>
                                                setKeyFor(unreadable)
                                            }
                                        >
                                            <KeyRound />
                                            Use a deploy key
                                        </Button>
                                    </div>
                                )}
                            </div>
                        )}
                        {keyFor && (
                            <DeployKeySetup
                                repository={keyFor}
                                serverId={data.server_id}
                                onReady={(access) =>
                                    applyDeployKey(keyFor, access)
                                }
                                onCancel={() => setKeyFor(null)}
                            />
                        )}
                        {inspection && (
                            <p className="flex items-start gap-2.5 rounded-[14px] bg-lime-soft px-3.5 py-3 text-[13px]">
                                <Sparkles
                                    className="mt-0.5 size-4 shrink-0 text-lime-text"
                                    aria-hidden
                                />
                                <span>
                                    {inspection.type
                                        ? `Looks like ${types.find((t) => t.value === inspection.type)?.label}. ${inspection.reason}`
                                        : inspection.reason}
                                </span>
                            </p>
                        )}
                        <InputError message={errors.repository} />
                    </section>
                )}

                {ready && (
                    <Panel
                        title="Site"
                        description="Its address and how it runs."
                        bodyClassName="space-y-5"
                    >
                        <div className="grid gap-2">
                            <Label>Domain</Label>
                            <Segmented
                                label="Domain"
                                options={[
                                    ['live', 'Live domain'],
                                    ['test', 'Test domain'],
                                ]}
                                value={data.domain_mode}
                                onChange={(mode) => {
                                    setData('domain_mode', mode);
                                    form.clearErrors('domain');
                                }}
                                className="w-fit"
                            />
                        </div>

                        {data.domain_mode === 'live' ? (
                            <Field
                                label="Live domain"
                                htmlFor="domain"
                                error={errors.domain}
                                hint={
                                    server
                                        ? `Point its DNS A record to ${server.ip_address}. SSL is issued automatically once it does.`
                                        : undefined
                                }
                            >
                                <Input
                                    id="domain"
                                    value={data.domain}
                                    onChange={(e) =>
                                        setData(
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
                            </Field>
                        ) : (
                            <Field
                                label="Name"
                                htmlFor="test_label"
                                error={errors.domain ?? errors.test_label}
                                hint="Works straight away with no DNS setup. Move it to your real domain later with Go live on the site page."
                            >
                                <div className="flex flex-wrap items-center gap-x-1 gap-y-2 font-mono text-sm">
                                    <Input
                                        id="test_label"
                                        value={data.test_label}
                                        onChange={(e) =>
                                            setData(
                                                'test_label',
                                                e.target.value
                                                    .toLowerCase()
                                                    .replace(
                                                        /[^a-z0-9-]/g,
                                                        '-',
                                                    ),
                                            )
                                        }
                                        placeholder={testLabel(data)}
                                        className="w-48 font-mono"
                                        autoComplete="off"
                                        maxLength={40}
                                    />
                                    <span className="text-muted-foreground">
                                        .{testSuffix(server?.ip_address)}
                                    </span>
                                </div>
                            </Field>
                        )}

                        {isWordPress && source === 'github' && (
                            <p className="flex items-start gap-2.5 rounded-[14px] bg-info-tint px-3.5 py-3 text-[13px]">
                                <Sparkles
                                    className="mt-0.5 size-4 shrink-0 text-info"
                                    aria-hidden
                                />
                                <span>
                                    This repository is a WordPress{' '}
                                    {data.wordpress_target?.split(':')[0]}. The
                                    panel installs WordPress on the domain, then
                                    deploys the repository into it on every
                                    push.
                                </span>
                            </p>
                        )}

                        {isWordPress && (
                            <div className="grid gap-4 sm:grid-cols-3">
                                <Field
                                    label="Site title"
                                    htmlFor="wp_title"
                                    error={errors['wordpress.title']}
                                >
                                    <Input
                                        id="wp_title"
                                        value={data.wordpress.title}
                                        onChange={(e) =>
                                            setData('wordpress', {
                                                ...data.wordpress,
                                                title: e.target.value,
                                            })
                                        }
                                        required
                                    />
                                </Field>
                                <Field
                                    label="Admin username"
                                    htmlFor="wp_user"
                                    error={errors['wordpress.user']}
                                >
                                    <Input
                                        id="wp_user"
                                        value={data.wordpress.user}
                                        onChange={(e) =>
                                            setData('wordpress', {
                                                ...data.wordpress,
                                                user: e.target.value,
                                            })
                                        }
                                        autoComplete={
                                            source === 'wordpress'
                                                ? 'off'
                                                : undefined
                                        }
                                        required
                                    />
                                </Field>
                                <Field
                                    label="Admin email"
                                    htmlFor="wp_email"
                                    error={errors['wordpress.email']}
                                >
                                    <Input
                                        id="wp_email"
                                        type="email"
                                        value={data.wordpress.email}
                                        onChange={(e) =>
                                            setData('wordpress', {
                                                ...data.wordpress,
                                                email: e.target.value,
                                            })
                                        }
                                        required
                                    />
                                </Field>
                                {source === 'wordpress' && (
                                    <p className="text-[12.5px] text-muted-foreground sm:col-span-3">
                                        The admin password is generated and
                                        shown on the site page. A MySQL database
                                        is created for WordPress.
                                    </p>
                                )}
                            </div>
                        )}

                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            {source === 'github' && (
                                <Field
                                    label="Type"
                                    htmlFor="type"
                                    error={errors.type}
                                >
                                    <NativeSelect
                                        id="type"
                                        value={data.type}
                                        onChange={(e) =>
                                            changeType(
                                                e.target.value as SiteTypeValue,
                                            )
                                        }
                                    >
                                        {types
                                            .filter(
                                                (t) =>
                                                    t.value !== 'wordpress' ||
                                                    data.wordpress_target,
                                            )
                                            .map((t) => (
                                                <option
                                                    key={t.value}
                                                    value={t.value}
                                                >
                                                    {t.label}
                                                </option>
                                            ))}
                                    </NativeSelect>
                                </Field>
                            )}
                            {source === 'github' && (
                                <Field
                                    label="Branch"
                                    htmlFor="branch"
                                    error={errors.branch}
                                >
                                    <NativeSelect
                                        id="branch"
                                        value={data.branch}
                                        onChange={(e) =>
                                            setData('branch', e.target.value)
                                        }
                                    >
                                        {(
                                            inspection?.branches ?? [
                                                data.branch,
                                            ]
                                        ).map((branch) => (
                                            <option key={branch} value={branch}>
                                                {branch}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </Field>
                            )}
                            {usesPhp && (
                                <Field
                                    label="PHP"
                                    htmlFor="php_version"
                                    error={errors.php_version}
                                >
                                    <NativeSelect
                                        id="php_version"
                                        value={data.php_version}
                                        onChange={(e) =>
                                            setData(
                                                'php_version',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        {(server?.php ?? []).map((v) => (
                                            <option key={v} value={v}>
                                                PHP {v}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </Field>
                            )}
                            {data.type === 'node' &&
                                (server?.node_versions.length ?? 0) > 0 && (
                                    <Field
                                        label="Node.js"
                                        htmlFor="node_version"
                                        error={errors.node_version}
                                    >
                                        <NativeSelect
                                            id="node_version"
                                            value={data.node_version}
                                            onChange={(e) =>
                                                setData(
                                                    'node_version',
                                                    e.target.value,
                                                )
                                            }
                                        >
                                            {(server?.node_versions ?? []).map(
                                                (v) => (
                                                    <option key={v} value={v}>
                                                        Node.js {v}
                                                        {v ===
                                                        server?.default_node
                                                            ? ' (default)'
                                                            : ''}
                                                    </option>
                                                ),
                                            )}
                                        </NativeSelect>
                                    </Field>
                                )}
                            {!isWordPress && (
                                <Field
                                    label="Database"
                                    htmlFor="database"
                                    error={errors.database}
                                >
                                    <NativeSelect
                                        id="database"
                                        value={data.database}
                                        onChange={(e) =>
                                            setData('database', e.target.value)
                                        }
                                    >
                                        <option value="">None</option>
                                        {server?.databases.includes(
                                            'mysql',
                                        ) && (
                                            <option value="mysql">MySQL</option>
                                        )}
                                        {server?.databases.includes(
                                            'postgresql',
                                        ) && (
                                            <option value="postgresql">
                                                PostgreSQL
                                            </option>
                                        )}
                                    </NativeSelect>
                                </Field>
                            )}
                        </div>

                        {(redisOffered ||
                            (source === 'github' &&
                                data.installation_id !== null)) && (
                            <div className="grid gap-3 sm:grid-cols-2">
                                {redisOffered && (
                                    <CheckTile
                                        checked={useRedis}
                                        onChange={(on) => setData('redis', on)}
                                        title="Use Redis"
                                    >
                                        {data.type === 'laravel'
                                            ? 'Its own Redis user and databases. Cache, queues and sessions use Redis.'
                                            : data.type === 'wordpress'
                                              ? 'Its own Redis user, written into wp-config.php for an object cache plugin.'
                                              : 'Its own Redis user, with the connection settings in .env.'}
                                        <InputError message={errors.redis} />
                                    </CheckTile>
                                )}
                                {source === 'github' &&
                                    data.installation_id !== null && (
                                        <CheckTile
                                            checked={data.auto_deploy}
                                            onChange={(on) =>
                                                setData('auto_deploy', on)
                                            }
                                            title="Deploy on push"
                                        >
                                            Every push to{' '}
                                            <span className="font-mono">
                                                {data.branch || 'the branch'}
                                            </span>{' '}
                                            deploys automatically.
                                        </CheckTile>
                                    )}
                            </div>
                        )}

                        {source === 'github' && (
                            <Collapsible className="border-t pt-4">
                                <CollapsibleTrigger className="group flex items-center gap-1 rounded-[9px] text-[13px] font-semibold text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                                    <ChevronRight
                                        className="size-4 transition-transform group-data-[state=open]:rotate-90"
                                        aria-hidden
                                    />
                                    Deploy script, web folder and domain aliases
                                </CollapsibleTrigger>
                                <CollapsibleContent className="mt-4 space-y-4">
                                    <Field
                                        label="Deploy script"
                                        htmlFor="deploy_script"
                                        error={errors.deploy_script}
                                        hint="Runs in each new release folder as the site's own user, before the release goes live."
                                    >
                                        <Textarea
                                            id="deploy_script"
                                            value={data.deploy_script}
                                            onChange={(e) =>
                                                setData(
                                                    'deploy_script',
                                                    e.target.value,
                                                )
                                            }
                                            className="min-h-36 bg-secondary font-mono text-xs"
                                            spellCheck={false}
                                        />
                                    </Field>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {data.type !== 'node' && (
                                            <Field
                                                label="Web folder"
                                                htmlFor="web_directory"
                                                error={errors.web_directory}
                                                hint="Inside the repository. Blank for the root."
                                            >
                                                <Input
                                                    id="web_directory"
                                                    value={data.web_directory}
                                                    onChange={(e) =>
                                                        setData(
                                                            'web_directory',
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="font-mono"
                                                    placeholder="public"
                                                />
                                            </Field>
                                        )}
                                        <Field
                                            label="Aliases"
                                            htmlFor="aliases"
                                            error={firstError(
                                                errors,
                                                'aliases',
                                            )}
                                            hint="Other domains for the same site, comma separated."
                                        >
                                            <Input
                                                id="aliases"
                                                value={data.aliases}
                                                onChange={(e) =>
                                                    setData(
                                                        'aliases',
                                                        e.target.value,
                                                    )
                                                }
                                                className="font-mono"
                                                placeholder="www.shop.example.com"
                                            />
                                        </Field>
                                    </div>
                                    {data.type === 'static' && (
                                        <label className="flex items-center gap-3 text-sm">
                                            <Checkbox
                                                checked={data.spa_fallback}
                                                onCheckedChange={(on) =>
                                                    setData(
                                                        'spa_fallback',
                                                        on === true,
                                                    )
                                                }
                                            />
                                            Single-page app: send unknown paths
                                            to index.html
                                        </label>
                                    )}
                                </CollapsibleContent>
                            </Collapsible>
                        )}
                    </Panel>
                )}

                <div
                    data-slot="card"
                    className="flex flex-col-reverse items-stretch gap-3 rounded-xl border bg-card px-5 py-4 shadow-card sm:flex-row sm:items-center sm:justify-between"
                >
                    <p
                        className="text-[12.5px] text-muted-foreground"
                        aria-live="polite"
                    >
                        {ready
                            ? 'Setup and the first deploy usually take 1–5 minutes.'
                            : 'Choose a repository to continue.'}
                    </p>
                    <Button
                        type="submit"
                        size="lg"
                        ref={cta}
                        disabled={!ready || processing}
                    >
                        {processing ? <Spinner /> : <Rocket aria-hidden />}
                        {source === 'wordpress'
                            ? 'Create WordPress site'
                            : 'Create & deploy'}
                    </Button>
                </div>
            </form>
        </>
    );
}

SitesCreate.layout = {
    breadcrumbs: [
        { title: 'Sites', href: index() },
        { title: 'New', href: create() },
    ],
};

/** The default name of a test domain: the repository or the WordPress title. */
function testLabel(data: {
    repository: string;
    wordpress: { title: string };
}): string {
    const source = data.repository.split('/').pop() || data.wordpress.title;
    const label = source
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 40);

    return label || 'site';
}

/** sslip.io resolves 203-0-113-10.sslip.io to 203.0.113.10, so no DNS is needed. */
function testSuffix(ip: string | undefined): string {
    return `${(ip ?? '0.0.0.0').replaceAll('.', '-')}.sslip.io`;
}

function Field({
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

/** A large choice tile: the chosen one gets a lime ring. */
function ChoiceCard({
    checked,
    onSelect,
    icon: Icon,
    label,
    detail,
}: Readonly<{
    checked: boolean;
    onSelect: () => void;
    icon: LucideIcon;
    label: string;
    detail: string;
}>) {
    return (
        <button
            type="button"
            role="radio"
            aria-checked={checked}
            onClick={onSelect}
            className={cn(
                'flex items-start gap-3 rounded-[14px] bg-card p-4 text-left transition-[box-shadow,background-color] duration-200 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                checked
                    ? 'shadow-[inset_0_0_0_2px_var(--primary)]'
                    : 'shadow-[inset_0_0_0_1px_var(--border)] hover:bg-wash',
            )}
        >
            <span
                className={cn(
                    'grid size-9 shrink-0 place-items-center rounded-[10px]',
                    checked
                        ? 'bg-lime text-primary-foreground'
                        : 'bg-secondary text-muted-foreground',
                )}
            >
                <Icon className="size-4" aria-hidden />
            </span>
            <span className="min-w-0">
                <span className="block text-[14px] font-semibold">{label}</span>
                <span className="mt-0.5 block text-[12.5px] text-muted-foreground">
                    {detail}
                </span>
            </span>
        </button>
    );
}

/** A checkbox on a sunken tile, with a title and a line of explanation. */
function CheckTile({
    checked,
    onChange,
    title,
    children,
}: Readonly<{
    checked: boolean;
    onChange: (on: boolean) => void;
    title: string;
    children: ReactNode;
}>) {
    return (
        <label className="flex cursor-pointer items-start gap-3 rounded-[14px] bg-secondary p-3.5 text-sm shadow-[inset_0_0_0_1px_var(--border)]">
            <Checkbox
                checked={checked}
                onCheckedChange={(on) => onChange(on === true)}
                className="mt-0.5"
            />
            <span>
                <span className="font-semibold">{title}</span>
                <span className="mt-0.5 block text-[12.5px] text-muted-foreground">
                    {children}
                </span>
            </span>
        </label>
    );
}

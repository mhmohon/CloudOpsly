import { Form, Head, Link, router } from '@inertiajs/react';
import {
    ChevronDown,
    ExternalLink,
    FolderGit2,
    Info,
    RefreshCw,
    TriangleAlert,
    Unplug,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Monogram } from '@/components/kit/monogram';
import { Panel } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Fact, FormFoot } from '@/layouts/settings/layout';
import {
    disconnect,
    importMethod as importApp,
    publicUrl as publicUrlRoute,
    register,
    show,
    sync,
} from '@/routes/github';

type Props = {
    publicUrl: string | null;
    canEditPublicUrl: boolean;
    appUrl: string;
    app: {
        name: string;
        slug: string;
        owner_login: string;
        html_url: string;
    } | null;
    installUrl: string | null;
    installations: {
        id: number;
        account_login: string;
        account_type: string;
        avatar_url: string | null;
        repository_selection: string | null;
    }[];
    webhookUrl: string;
    reachable: boolean;
    hasWebhook: boolean;
    missingPermissions: string[];
    permissionsUrl: string | null;
};

const permissionLabels: Record<string, string> = {
    checks: 'Checks: Read-only',
    statuses: 'Commit statuses: Read and write',
    deployments: 'Deployments: Read and write',
    contents: 'Contents: Read-only',
    metadata: 'Metadata: Read-only',
};

export default function GitHubSettings({
    publicUrl,
    canEditPublicUrl,
    appUrl,
    app,
    installUrl,
    installations,
    webhookUrl,
    reachable,
    hasWebhook,
    missingPermissions,
    permissionsUrl,
}: Readonly<Props>) {
    const [organization, setOrganization] = useState('');

    return (
        <>
            <Head title="GitHub" />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <div className="flex min-w-0 flex-col gap-4 xl:col-span-8">
                    <Panel
                        title="GitHub App"
                        description="A private app on your GitHub account that lets the panel read the repositories you choose and receive push events. It cannot change your code."
                        action={
                            app === null ? (
                                <Tag tone="muted">Not connected</Tag>
                            ) : (
                                <Tag tone="ok">Connected</Tag>
                            )
                        }
                    >
                        {app === null ? (
                            <div className="space-y-4">
                                <p className="text-[13px] text-secondary-foreground">
                                    GitHub creates the app from settings the
                                    panel sends, so there is nothing to fill in.
                                    You confirm once on GitHub, then choose
                                    which repositories it can see. If GitHub
                                    shows a long, empty form, it made you sign
                                    in first and lost the settings: come back
                                    and click the button again.
                                </p>
                                <div className="grid gap-2 md:max-w-[calc(50%-0.5rem)]">
                                    <Label htmlFor="organization">
                                        Organization{' '}
                                        <span className="font-normal text-muted-foreground">
                                            (optional)
                                        </span>
                                    </Label>
                                    <Input
                                        id="organization"
                                        value={organization}
                                        onChange={(e) =>
                                            setOrganization(e.target.value)
                                        }
                                        placeholder="Leave blank for your personal account"
                                        autoComplete="off"
                                    />
                                </div>
                                {!reachable && (
                                    <Callout title="Push-to-deploy needs a public URL">
                                        <p>
                                            GitHub can&apos;t reach{' '}
                                            <span className="font-mono">
                                                {publicUrl ?? appUrl}
                                            </span>
                                            , so the app is created without a
                                            webhook. Private repositories and
                                            the Deploy button work; pushes
                                            don&apos;t deploy by themselves.
                                        </p>
                                        <p>
                                            For push deploys, save a public URL
                                            first (a tunnel works), or add it
                                            later.
                                        </p>
                                    </Callout>
                                )}
                                <FormFoot status="Nothing to fill in on GitHub">
                                    <Button asChild>
                                        <a
                                            href={
                                                register({
                                                    query: organization
                                                        ? { organization }
                                                        : {},
                                                }).url
                                            }
                                        >
                                            <FolderGit2 aria-hidden />
                                            Create GitHub App
                                        </a>
                                    </Button>
                                </FormFoot>
                            </div>
                        ) : (
                            <div className="space-y-5">
                                <dl className="grid gap-3 md:grid-cols-2">
                                    <Fact label="App">
                                        <a
                                            href={app.html_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1 rounded-sm text-lime-text underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                        >
                                            {app.name}
                                            <ExternalLink
                                                className="size-3"
                                                aria-hidden
                                            />
                                        </a>
                                        <span className="block text-[12.5px] font-normal text-muted-foreground">
                                            owned by {app.owner_login}
                                        </span>
                                    </Fact>
                                    <Fact label="Webhook">
                                        {hasWebhook ? (
                                            <span className="font-mono text-[12.5px] font-medium break-all">
                                                {webhookUrl}
                                            </span>
                                        ) : (
                                            <span className="block text-[12.5px] font-normal text-muted-foreground">
                                                None yet, so pushes don&apos;t
                                                deploy by themselves. Save a
                                                public URL, then in the{' '}
                                                <a
                                                    href={app.html_url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-semibold text-lime-text underline-offset-4 hover:underline"
                                                >
                                                    app&apos;s settings
                                                </a>{' '}
                                                tick <strong>Active</strong>{' '}
                                                under Webhook and{' '}
                                                <strong>Push</strong> under
                                                Subscribe to events.
                                            </span>
                                        )}
                                    </Fact>
                                </dl>

                                {missingPermissions.length > 0 &&
                                    permissionsUrl && (
                                        <Callout title="The app needs more permissions">
                                            <p>
                                                Showing deploy results on GitHub
                                                and waiting for CI checks need
                                                permissions this app was made
                                                without. On the{' '}
                                                <a
                                                    href={permissionsUrl}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="font-semibold underline underline-offset-2"
                                                >
                                                    app&apos;s permissions page
                                                </a>
                                                , set:
                                            </p>
                                            <ul className="list-disc pl-5">
                                                {missingPermissions.map(
                                                    (permission) => (
                                                        <li key={permission}>
                                                            {permissionLabels[
                                                                permission
                                                            ] ?? permission}
                                                        </li>
                                                    ),
                                                )}
                                            </ul>
                                            <p>
                                                Under Subscribe to events, also
                                                tick{' '}
                                                <strong>Check suite</strong> and{' '}
                                                <strong>Status</strong>. Save,
                                                accept the new permissions on
                                                each account GitHub asks about,
                                                then press Sync here.
                                            </p>
                                        </Callout>
                                    )}

                                <div>
                                    <h3 className="mb-1 text-[12px] font-bold tracking-[0.08em] text-muted-foreground uppercase">
                                        Connected accounts
                                    </h3>
                                    {installations.length === 0 ? (
                                        <Callout
                                            tone="info"
                                            title="Not installed yet"
                                        >
                                            Install the app on your account and
                                            choose its repositories. Then press
                                            Sync if this page does not update by
                                            itself.
                                        </Callout>
                                    ) : (
                                        <ul className="row-list">
                                            {installations.map(
                                                (installation) => (
                                                    <li key={installation.id}>
                                                        {installation.avatar_url ? (
                                                            <img
                                                                src={
                                                                    installation.avatar_url
                                                                }
                                                                alt=""
                                                                className="size-9 shrink-0 rounded-full"
                                                            />
                                                        ) : (
                                                            <Monogram
                                                                name={
                                                                    installation.account_login
                                                                }
                                                                round
                                                            />
                                                        )}
                                                        <div className="min-w-0 flex-1">
                                                            <p className="truncate text-[13.5px] font-semibold">
                                                                {
                                                                    installation.account_login
                                                                }
                                                            </p>
                                                            <p className="text-[12.5px] text-muted-foreground">
                                                                {
                                                                    installation.account_type
                                                                }
                                                            </p>
                                                        </div>
                                                        <Tag tone="muted">
                                                            {installation.repository_selection ===
                                                            'all'
                                                                ? 'All repositories'
                                                                : 'Selected repositories'}
                                                        </Tag>
                                                    </li>
                                                ),
                                            )}
                                        </ul>
                                    )}
                                </div>

                                <div className="flex flex-wrap items-center gap-2 border-t pt-4">
                                    <Button
                                        variant="ghost"
                                        className="text-err hover:bg-err-tint hover:text-err"
                                        onClick={() => {
                                            if (
                                                window.confirm(
                                                    'Forget this GitHub App? Sites deploying from it must be removed first.',
                                                )
                                            ) {
                                                router.delete(disconnect().url);
                                            }
                                        }}
                                    >
                                        <Unplug aria-hidden />
                                        Forget app
                                    </Button>
                                    <div className="ml-auto flex flex-wrap gap-2">
                                        <Button
                                            variant="outline"
                                            onClick={() =>
                                                router.post(
                                                    sync().url,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <RefreshCw aria-hidden />
                                            Sync
                                        </Button>
                                        {installUrl && (
                                            <Button asChild>
                                                <a href={installUrl}>
                                                    <FolderGit2 aria-hidden />
                                                    {installations.length === 0
                                                        ? 'Install on GitHub'
                                                        : 'Add an account or change repositories'}
                                                </a>
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            </div>
                        )}
                    </Panel>

                    {app === null && (
                        <ManualApp
                            base={publicUrl ?? appUrl}
                            reachable={reachable}
                        />
                    )}
                </div>

                <div className="flex min-w-0 flex-col gap-4 xl:col-span-4">
                    <Panel
                        title="Public URL"
                        description="The https:// address GitHub can reach this panel on. Push-to-deploy needs it. Deploy buttons work without it."
                        action={
                            reachable ? (
                                <Tag tone="ok">Reachable</Tag>
                            ) : (
                                <Tag tone="warn">Not public</Tag>
                            )
                        }
                    >
                        {!canEditPublicUrl ? (
                            <p className="text-[13px] text-muted-foreground">
                                {publicUrl ? (
                                    <code className="rounded-[5px] bg-secondary px-1 py-0.5 font-mono text-[12px] text-foreground">
                                        {publicUrl}
                                    </code>
                                ) : (
                                    'Not set yet.'
                                )}{' '}
                                The whole panel shares this address, so only the
                                panel owner’s workspace changes it.
                            </p>
                        ) : (
                            <Form
                                {...publicUrlRoute.form()}
                                options={{ preserveScroll: true }}
                            >
                                {({ processing, errors, isDirty }) => (
                                    <>
                                        <div className="grid gap-2">
                                            <Label htmlFor="public_url">
                                                Public URL
                                            </Label>
                                            <Input
                                                id="public_url"
                                                name="public_url"
                                                defaultValue={publicUrl ?? ''}
                                                placeholder="https://panel.example.com"
                                                className="font-mono"
                                            />
                                            <InputError
                                                message={errors.public_url}
                                            />
                                            {!reachable && (
                                                <p className="text-[12.5px] text-muted-foreground">
                                                    Testing on this computer?
                                                    Run a tunnel such as{' '}
                                                    <code className="rounded-[5px] bg-secondary px-1 py-0.5 font-mono text-[11.5px] text-foreground">
                                                        cloudflared tunnel --url{' '}
                                                        {appUrl}
                                                    </code>{' '}
                                                    and paste the address it
                                                    prints.
                                                </p>
                                            )}
                                        </div>
                                        <FormFoot
                                            className="mt-4"
                                            status={
                                                isDirty
                                                    ? 'Unsaved changes'
                                                    : undefined
                                            }
                                        >
                                            <Button
                                                type="submit"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                {processing && <Spinner />}
                                                Save
                                            </Button>
                                        </FormFoot>
                                    </>
                                )}
                            </Form>
                        )}
                    </Panel>

                    <div className="flex items-start gap-2.5 rounded-[14px] bg-secondary p-3.5 text-[12.5px] text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]">
                        <Info className="mt-px size-4 shrink-0" aria-hidden />
                        <p>
                            Public repositories can be deployed without the app.{' '}
                            <Link
                                href="/sites/create"
                                className="rounded-sm font-semibold text-lime-text underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                Create a site
                            </Link>
                            .
                        </p>
                    </div>
                </div>
            </div>
        </>
    );
}

/** A tinted note inside a panel: amber for something to fix, blue for a next step. */
function Callout({
    title,
    tone = 'warn',
    children,
}: Readonly<{
    title: string;
    tone?: 'warn' | 'info';
    children: ReactNode;
}>) {
    return (
        <Alert
            className={
                tone === 'warn'
                    ? 'rounded-[14px] border-0 bg-warn-tint'
                    : 'rounded-[14px] border-0 bg-info-tint'
            }
        >
            {tone === 'warn' ? (
                <TriangleAlert className="text-warn" aria-hidden />
            ) : (
                <Info className="text-info" aria-hidden />
            )}
            <AlertTitle className="font-semibold">{title}</AlertTitle>
            <AlertDescription className="space-y-2 text-secondary-foreground">
                {children}
            </AlertDescription>
        </Alert>
    );
}

GitHubSettings.layout = {
    breadcrumbs: [{ title: 'GitHub', href: show() }],
};

/** Values to type into GitHub's "Create GitHub App" form, and a form to connect the result. */
function ManualApp({
    base,
    reachable,
}: Readonly<{ base: string; reachable: boolean }>) {
    const values: [string, string][] = [
        ['GitHub App name', 'Any unique name, such as Cloud Panel Deploys'],
        ['Homepage URL', base],
        ['Callback URL (Redirect URI)', 'Leave empty, or press Delete'],
        ['Setup URL', `${base}/settings/github/installed`],
        ['Redirect on update', 'Tick'],
        ...(reachable
            ? ([
                  ['Webhook: Active', 'Tick'],
                  ['Webhook URL', `${base}/webhooks/github`],
                  [
                      'Webhook secret',
                      'A long random string. Run: openssl rand -hex 32',
                  ],
              ] as [string, string][])
            : ([['Webhook: Active', 'Untick (the panel is not public)']] as [
                  string,
                  string,
              ][])),
        [
            'Repository permissions',
            'Contents: Read-only. Metadata: Read-only is added by itself',
        ],
        ['Subscribe to events', reachable ? 'Push' : 'Nothing'],
        ['Where can it be installed', 'Only on this account'],
    ];

    return (
        <Panel flush>
            <details className="group">
                <summary className="flex cursor-pointer list-none items-center justify-between gap-3 rounded-b-xl px-5 pb-[18px] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none [&::-webkit-details-marker]:hidden">
                    <span>
                        <span className="block text-[15px] leading-tight font-semibold tracking-[-0.005em]">
                            Created the app by hand on GitHub instead?
                        </span>
                        <span className="mt-1 block text-[12.5px] text-muted-foreground">
                            Connect it with its Client ID and private key
                        </span>
                    </span>
                    <ChevronDown
                        className="size-4 shrink-0 text-muted-foreground transition-transform duration-300 group-open:rotate-180"
                        aria-hidden
                    />
                </summary>
                <div className="space-y-5 border-t px-5 pt-4 pb-5">
                    <div className="space-y-3">
                        <p className="text-[13px] text-muted-foreground">
                            Fill GitHub&apos;s form like this. Leave everything
                            not listed as it is.
                        </p>
                        <dl className="divide-y rounded-[14px] bg-secondary text-[13px] shadow-[inset_0_0_0_1px_var(--border)]">
                            {values.map(([field, value]) => (
                                <div
                                    key={field}
                                    className="grid gap-1 px-3.5 py-2.5 sm:grid-cols-[13rem_1fr] sm:gap-4"
                                >
                                    <dt className="text-muted-foreground">
                                        {field}
                                    </dt>
                                    <dd className="font-mono text-[12px] break-all sm:pt-0.5">
                                        {value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <p className="text-[13px] text-muted-foreground">
                            After clicking Create GitHub App, copy the{' '}
                            <strong className="text-foreground">
                                Client ID
                            </strong>
                            , then scroll down and click{' '}
                            <strong className="text-foreground">
                                Generate a private key
                            </strong>
                            . GitHub downloads a .pem file.
                        </p>
                    </div>

                    <Form
                        {...importApp.form()}
                        encType="multipart/form-data"
                        className="border-t pt-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="client_id">
                                            Client ID
                                        </Label>
                                        <Input
                                            id="client_id"
                                            name="client_id"
                                            placeholder="Iv23li…"
                                            className="font-mono"
                                            autoComplete="off"
                                            required
                                        />
                                        <InputError
                                            message={errors.client_id}
                                        />
                                    </div>
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="private_key">
                                            Private key (.pem file)
                                        </Label>
                                        <Input
                                            id="private_key"
                                            name="private_key"
                                            type="file"
                                            accept=".pem"
                                            required
                                        />
                                        <InputError
                                            message={errors.private_key}
                                        />
                                    </div>
                                    <div className="grid content-start gap-2 md:col-span-2">
                                        <Label htmlFor="webhook_secret">
                                            Webhook secret
                                        </Label>
                                        <Input
                                            id="webhook_secret"
                                            name="webhook_secret"
                                            type="password"
                                            className="font-mono md:max-w-[calc(50%-0.5rem)]"
                                            autoComplete="off"
                                            required
                                        />
                                        <p className="text-[12.5px] text-muted-foreground">
                                            The same string you typed into
                                            GitHub. If you left the webhook off,
                                            type any long random string.
                                        </p>
                                        <InputError
                                            message={errors.webhook_secret}
                                        />
                                    </div>
                                </div>
                                <FormFoot>
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        Connect app
                                    </Button>
                                </FormFoot>
                            </>
                        )}
                    </Form>
                </div>
            </details>
        </Panel>
    );
}

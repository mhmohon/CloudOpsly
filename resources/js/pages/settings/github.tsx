import { Form, Head, Link, router } from '@inertiajs/react';
import { ExternalLink, FolderGit2, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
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
            <div className="space-y-10">
                <section className="space-y-4">
                    <Heading
                        variant="small"
                        title="Public URL"
                        description="The https:// address GitHub can reach this panel on. Push-to-deploy needs it. Deploy buttons work without it."
                    />
                    <Form
                        {...publicUrlRoute.form()}
                        options={{ preserveScroll: true }}
                        className="space-y-2"
                    >
                        {({ processing, errors }) => (
                            <>
                                <Label htmlFor="public_url" className="sr-only">
                                    Public URL
                                </Label>
                                <div className="flex gap-2">
                                    <Input
                                        id="public_url"
                                        name="public_url"
                                        defaultValue={publicUrl ?? ''}
                                        placeholder="https://panel.example.com"
                                        className="font-mono"
                                    />
                                    <Button
                                        type="submit"
                                        variant="outline"
                                        disabled={processing}
                                    >
                                        {processing && <Spinner />}
                                        Save
                                    </Button>
                                </div>
                                <InputError message={errors.public_url} />
                                {!reachable && (
                                    <p className="text-sm text-muted-foreground">
                                        Testing on this computer? Run a tunnel
                                        such as{' '}
                                        <code className="font-mono text-xs">
                                            cloudflared tunnel --url {appUrl}
                                        </code>{' '}
                                        and paste the address it prints.
                                    </p>
                                )}
                            </>
                        )}
                    </Form>
                </section>

                <section className="space-y-4">
                    <Heading
                        variant="small"
                        title="GitHub App"
                        description="A private app on your GitHub account that lets the panel read the repositories you choose and receive push events. It cannot change your code."
                    />

                    {app === null ? (
                        <div className="space-y-4 rounded-xl border bg-card p-5 shadow-card">
                            <p className="text-sm">
                                GitHub creates the app from settings the panel
                                sends, so there is nothing to fill in. You
                                confirm once on GitHub, then choose which
                                repositories it can see. If GitHub shows a long,
                                empty form, it made you sign in first and lost
                                the settings: come back and click the button
                                again.
                            </p>
                            <div className="grid gap-2">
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
                                    className="max-w-sm"
                                    autoComplete="off"
                                />
                            </div>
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
                            {!reachable && (
                                <Alert>
                                    <AlertTitle>
                                        Push-to-deploy needs a public URL
                                    </AlertTitle>
                                    <AlertDescription>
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
                                            above first (a tunnel works), or add
                                            it later.
                                        </p>
                                    </AlertDescription>
                                </Alert>
                            )}
                        </div>
                    ) : (
                        <div className="space-y-5 rounded-xl border bg-card p-5 shadow-card">
                            <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                                <dt className="text-muted-foreground">App</dt>
                                <dd>
                                    <a
                                        href={app.html_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1 underline underline-offset-2"
                                    >
                                        {app.name}
                                        <ExternalLink
                                            className="size-3"
                                            aria-hidden
                                        />
                                    </a>{' '}
                                    <span className="text-muted-foreground">
                                        owned by {app.owner_login}
                                    </span>
                                </dd>
                                <dt className="text-muted-foreground">
                                    Webhook
                                </dt>
                                <dd className="text-xs">
                                    {hasWebhook ? (
                                        <span className="font-mono break-all">
                                            {webhookUrl}
                                        </span>
                                    ) : (
                                        <span className="text-muted-foreground">
                                            None yet, so pushes don&apos;t
                                            deploy by themselves. Save a public
                                            URL above, then in the{' '}
                                            <a
                                                href={app.html_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="underline underline-offset-2"
                                            >
                                                app&apos;s settings
                                            </a>{' '}
                                            tick <strong>Active</strong> under
                                            Webhook and <strong>Push</strong>{' '}
                                            under Subscribe to events.
                                        </span>
                                    )}
                                </dd>
                            </dl>

                            {missingPermissions.length > 0 &&
                                permissionsUrl && (
                                    <Alert>
                                        <AlertTitle>
                                            The app needs more permissions
                                        </AlertTitle>
                                        <AlertDescription>
                                            <p>
                                                Showing deploy results on GitHub
                                                and waiting for CI checks need
                                                permissions this app was made
                                                without. On the{' '}
                                                <a
                                                    href={permissionsUrl}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="underline underline-offset-2"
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
                                        </AlertDescription>
                                    </Alert>
                                )}

                            <div className="space-y-2">
                                <h3 className="text-sm font-medium">
                                    Connected accounts
                                </h3>
                                {installations.length === 0 ? (
                                    <Alert>
                                        <AlertTitle>
                                            Not installed yet
                                        </AlertTitle>
                                        <AlertDescription>
                                            Install the app on your account and
                                            choose its repositories. Then press
                                            Sync if this page does not update by
                                            itself.
                                        </AlertDescription>
                                    </Alert>
                                ) : (
                                    <ul className="divide-y rounded-lg border text-sm">
                                        {installations.map((installation) => (
                                            <li
                                                key={installation.id}
                                                className="flex items-center gap-3 px-4 py-2.5"
                                            >
                                                {installation.avatar_url && (
                                                    <img
                                                        src={
                                                            installation.avatar_url
                                                        }
                                                        alt=""
                                                        className="size-6 rounded-full"
                                                    />
                                                )}
                                                <span className="font-medium">
                                                    {installation.account_login}
                                                </span>
                                                <span className="text-muted-foreground">
                                                    {installation.account_type}
                                                    {installation.repository_selection ===
                                                    'all'
                                                        ? ' · all repositories'
                                                        : ' · selected repositories'}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>

                            <div className="flex flex-wrap gap-2">
                                {installUrl && (
                                    <Button asChild variant="outline">
                                        <a href={installUrl}>
                                            <FolderGit2 aria-hidden />
                                            {installations.length === 0
                                                ? 'Install on GitHub'
                                                : 'Add an account or change repositories'}
                                        </a>
                                    </Button>
                                )}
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
                                <Button
                                    variant="ghost"
                                    className="text-destructive"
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
                                    Forget app
                                </Button>
                            </div>
                        </div>
                    )}
                </section>

                {app === null && (
                    <ManualApp
                        base={publicUrl ?? appUrl}
                        reachable={reachable}
                    />
                )}

                <p className="text-sm text-muted-foreground">
                    Public repositories can be deployed without the app.{' '}
                    <Link
                        href="/sites/create"
                        className="underline underline-offset-2"
                    >
                        Create a site
                    </Link>
                    .
                </p>
            </div>
        </>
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
        <details className="group rounded-xl border bg-card p-5 shadow-card">
            <summary className="cursor-pointer text-sm font-medium">
                Created the app by hand on GitHub instead?
            </summary>
            <div className="mt-4 space-y-5">
                <div className="space-y-2">
                    <p className="text-sm text-muted-foreground">
                        Fill GitHub&apos;s form like this. Leave everything not
                        listed as it is.
                    </p>
                    <dl className="grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-[13rem_1fr]">
                        {values.map(([field, value]) => (
                            <div key={field} className="contents">
                                <dt className="text-muted-foreground">
                                    {field}
                                </dt>
                                <dd className="font-mono text-xs break-all sm:pt-0.5">
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                    <p className="text-sm text-muted-foreground">
                        After clicking Create GitHub App, copy the{' '}
                        <strong>Client ID</strong>, then scroll down and click{' '}
                        <strong>Generate a private key</strong>. GitHub
                        downloads a .pem file.
                    </p>
                </div>

                <Form
                    {...importApp.form()}
                    encType="multipart/form-data"
                    className="grid gap-4"
                >
                    {({ processing, errors }) => (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="client_id">Client ID</Label>
                                <Input
                                    id="client_id"
                                    name="client_id"
                                    placeholder="Iv23li…"
                                    className="max-w-sm font-mono"
                                    autoComplete="off"
                                    required
                                />
                                <InputError message={errors.client_id} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="private_key">
                                    Private key (.pem file)
                                </Label>
                                <Input
                                    id="private_key"
                                    name="private_key"
                                    type="file"
                                    accept=".pem"
                                    className="max-w-sm"
                                    required
                                />
                                <InputError message={errors.private_key} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="webhook_secret">
                                    Webhook secret
                                </Label>
                                <Input
                                    id="webhook_secret"
                                    name="webhook_secret"
                                    type="password"
                                    className="max-w-sm font-mono"
                                    autoComplete="off"
                                    required
                                />
                                <p className="text-sm text-muted-foreground">
                                    The same string you typed into GitHub. If
                                    you left the webhook off, type any long
                                    random string.
                                </p>
                                <InputError message={errors.webhook_secret} />
                            </div>
                            <div>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    Connect app
                                </Button>
                            </div>
                        </>
                    )}
                </Form>
            </div>
        </details>
    );
}

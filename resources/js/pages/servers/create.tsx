import { Head, Link, useForm } from '@inertiajs/react';
import { ChevronRight, Plug } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useMagnetic } from '@/hooks/use-magnetic';
import { cn } from '@/lib/utils';
import { create, index, store } from '@/routes/servers';
import type { SoftwareOptions } from '@/types';

type Props = {
    phpVersions: string[];
    defaults: SoftwareOptions;
    nodeVersions: string[];
};

export default function ServersCreate({
    phpVersions,
    defaults,
    nodeVersions,
}: Readonly<Props>) {
    const form = useForm({
        name: '',
        ip_address: '',
        password: '',
        ssh_port: '22',
        ssh_user: 'root',
        ...defaults,
        node: Array.isArray(defaults.node) ? defaults.node : [],
    });
    const { data, setData, errors, processing } = form;
    const cta = useMagnetic<HTMLButtonElement>();

    const advancedHasErrors = Boolean(errors.ssh_port || errors.ssh_user);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(store().url, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Connect server" />
            <form
                onSubmit={submit}
                className="mx-auto flex w-full max-w-3xl flex-col gap-4"
            >
                <PageHeader
                    title="Connect a server"
                    description="Use a fresh Ubuntu 22.04, 24.04 or 26.04 server from any provider. The panel logs in, installs the software you pick below, and keeps the server ready for sites."
                    className="mb-1"
                />

                <Panel
                    title="Server"
                    description="Where it is and how the panel logs in."
                >
                    <div className="grid gap-5">
                        <div className="grid gap-5 md:grid-cols-2">
                            <Field
                                label="Name"
                                error={errors.name}
                                htmlFor="name"
                            >
                                <Input
                                    id="name"
                                    value={data.name}
                                    onChange={(e) =>
                                        setData('name', e.target.value)
                                    }
                                    placeholder="production-1"
                                    autoComplete="off"
                                    autoFocus
                                    required
                                />
                            </Field>
                            <Field
                                label="IP address"
                                error={errors.ip_address}
                                htmlFor="ip_address"
                            >
                                <Input
                                    id="ip_address"
                                    value={data.ip_address}
                                    onChange={(e) =>
                                        setData('ip_address', e.target.value)
                                    }
                                    placeholder="203.0.113.10"
                                    className="font-mono"
                                    autoComplete="off"
                                    inputMode="decimal"
                                    required
                                />
                            </Field>
                        </div>
                        <Field
                            label={`${data.ssh_user === 'root' ? 'Root' : data.ssh_user} password`}
                            error={errors.password}
                            htmlFor="password"
                            hint="Used once to install the panel's own SSH key, then forgotten. If the server only accepts SSH keys, leave this blank and you'll get a command to paste on it instead."
                        >
                            <PasswordInput
                                id="password"
                                value={data.password}
                                onChange={(e) =>
                                    setData('password', e.target.value)
                                }
                                autoComplete="off"
                            />
                        </Field>

                        <Collapsible defaultOpen={advancedHasErrors}>
                            <CollapsibleTrigger className="group flex h-8 items-center gap-1 rounded-[9px] text-[13px] font-semibold text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none">
                                <ChevronRight
                                    className="size-4 transition-transform group-data-[state=open]:rotate-90"
                                    aria-hidden
                                />
                                SSH port and user
                            </CollapsibleTrigger>
                            <CollapsibleContent className="mt-3 grid gap-5 rounded-[14px] bg-secondary p-3.5 shadow-[inset_0_0_0_1px_var(--border)] md:grid-cols-2">
                                <Field
                                    label="SSH port"
                                    error={errors.ssh_port}
                                    htmlFor="ssh_port"
                                >
                                    <Input
                                        id="ssh_port"
                                        value={data.ssh_port}
                                        onChange={(e) =>
                                            setData('ssh_port', e.target.value)
                                        }
                                        inputMode="numeric"
                                        className="font-mono"
                                    />
                                </Field>
                                <Field
                                    label="SSH user"
                                    error={errors.ssh_user}
                                    htmlFor="ssh_user"
                                    hint="Root, or a user with passwordless sudo."
                                >
                                    <Input
                                        id="ssh_user"
                                        value={data.ssh_user}
                                        onChange={(e) =>
                                            setData('ssh_user', e.target.value)
                                        }
                                        className="font-mono"
                                        autoComplete="off"
                                    />
                                </Field>
                            </CollapsibleContent>
                        </Collapsible>
                    </div>
                </Panel>

                <Panel
                    title="Software"
                    description="Always installed: Nginx, Certbot for SSL, Supervisor, a firewall that allows only SSH and web traffic, fail2ban, and automatic security updates."
                    flush
                >
                    <div className="grid gap-5 px-5 pb-5">
                        <VersionPicker
                            legend="PHP versions"
                            description="Each site picks one of these. The newest one selected is the default on the command line. Composer and WP-CLI come with PHP. More can be added later."
                            versions={phpVersions}
                            selected={data.php}
                            onChange={(next) => setData('php', next)}
                            error={errors.php}
                        />

                        <VersionPicker
                            legend="Node.js versions"
                            description="For building frontends and running Node apps. Each Node.js site picks one; the newest is the default for the node command. Choose none to skip Node.js."
                            versions={nodeVersions}
                            selected={data.node}
                            onChange={(next) => setData('node', next)}
                            error={errors.node}
                        />

                        <div className="grid gap-3 md:grid-cols-2">
                            <SoftwareToggle
                                checked={data.mysql}
                                onChange={(on) => setData('mysql', on)}
                                title="MySQL"
                                description="Needed for WordPress."
                            />
                            <SoftwareToggle
                                checked={data.postgresql}
                                onChange={(on) => setData('postgresql', on)}
                                title="PostgreSQL"
                                description="An alternative database for apps."
                            />
                            <SoftwareToggle
                                checked={data.redis}
                                onChange={(on) => setData('redis', on)}
                                title="Redis"
                                description="Cache and queues for Laravel."
                            />
                        </div>
                    </div>

                    <div className="flex flex-col-reverse items-stretch gap-3 border-t px-5 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <p
                            className="text-[12.5px] text-muted-foreground"
                            aria-live="polite"
                        >
                            {processing
                                ? 'Logging in and checking the server. This takes a few seconds.'
                                : 'Setup usually takes 3–10 minutes after connecting.'}
                        </p>
                        <div className="flex items-center justify-end gap-2">
                            <Button asChild variant="ghost">
                                <Link href={index()}>Cancel</Link>
                            </Button>
                            <Button
                                type="submit"
                                disabled={processing}
                                ref={cta}
                            >
                                {processing ? (
                                    <Spinner />
                                ) : (
                                    <Plug aria-hidden />
                                )}
                                {processing ? 'Connecting…' : 'Connect server'}
                            </Button>
                        </div>
                    </div>
                </Panel>
            </form>
        </>
    );
}

ServersCreate.layout = {
    breadcrumbs: [
        { title: 'Servers', href: index() },
        { title: 'Connect', href: create() },
    ],
};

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
        <div className="grid gap-2">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {hint && !error && (
                <p className="text-[12.5px] text-muted-foreground">{hint}</p>
            )}
            <InputError message={error} />
        </div>
    );
}

function SoftwareToggle({
    checked,
    onChange,
    title,
    description,
}: Readonly<{
    checked: boolean;
    onChange: (on: boolean) => void;
    title: string;
    description: string;
}>) {
    return (
        <label
            className={cn(
                'flex cursor-pointer items-start gap-3 rounded-[14px] p-3.5 transition-colors has-focus-visible:ring-2 has-focus-visible:ring-ring',
                checked
                    ? 'bg-lime-soft shadow-[inset_0_0_0_1px_var(--primary)]'
                    : 'bg-secondary shadow-[inset_0_0_0_1px_var(--border)] hover:bg-wash',
            )}
        >
            <Checkbox
                checked={checked}
                onCheckedChange={(on) => onChange(on === true)}
                className="mt-0.5"
            />
            <span className="space-y-0.5">
                <span className="block text-sm font-semibold">{title}</span>
                <span className="block text-[12.5px] text-muted-foreground">
                    {description}
                </span>
            </span>
        </label>
    );
}

/** A row of checkable version chips, kept in the order they are offered. */
function VersionPicker({
    legend,
    description,
    versions,
    selected,
    onChange,
    error,
}: Readonly<{
    legend: string;
    description: string;
    versions: string[];
    selected: string[];
    onChange: (next: string[]) => void;
    error?: string;
}>) {
    function toggle(version: string, on: boolean) {
        onChange(
            on
                ? versions.filter((v) => v === version || selected.includes(v))
                : selected.filter((v) => v !== version),
        );
    }

    return (
        <fieldset className="grid gap-2">
            <legend className="text-[12.5px] font-semibold">{legend}</legend>
            <p className="text-[12.5px] text-muted-foreground">{description}</p>
            <div className="flex flex-wrap gap-2 pt-1">
                {versions.map((version) => {
                    const checked = selected.includes(version);

                    return (
                        <label
                            key={version}
                            className={cn(
                                'flex h-10 cursor-pointer items-center gap-2 rounded-[11px] px-3 font-mono text-sm transition-colors has-focus-visible:ring-2 has-focus-visible:ring-ring',
                                checked
                                    ? 'bg-lime-soft text-lime-text shadow-[inset_0_0_0_1px_var(--primary)]'
                                    : 'shadow-[inset_0_0_0_1px_var(--input)] hover:bg-wash',
                            )}
                        >
                            <Checkbox
                                checked={checked}
                                onCheckedChange={(on) =>
                                    toggle(version, on === true)
                                }
                            />
                            {version}
                        </label>
                    );
                })}
            </div>
            <InputError message={error} />
        </fieldset>
    );
}

import { Head, useForm } from '@inertiajs/react';
import { ChevronRight, Plug } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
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
import { RevealText } from '@/components/reveal-text';
import { cn } from '@/lib/utils';
import { create, index, store } from '@/routes/servers';
import type { SoftwareOptions } from '@/types';

type Props = {
    phpVersions: string[];
    defaults: SoftwareOptions;
    nodeMajor: string;
};

export default function ServersCreate({
    phpVersions,
    defaults,
    nodeMajor,
}: Readonly<Props>) {
    const form = useForm({
        name: '',
        ip_address: '',
        password: '',
        ssh_port: '22',
        ssh_user: 'root',
        ...defaults,
    });
    const { data, setData, errors, processing } = form;

    const advancedHasErrors = Boolean(errors.ssh_port || errors.ssh_user);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(store().url, { preserveScroll: true });
    }

    function togglePhp(version: string, on: boolean) {
        setData(
            'php',
            on
                ? phpVersions.filter(
                      (v) => v === version || data.php.includes(v),
                  )
                : data.php.filter((v) => v !== version),
        );
    }

    return (
        <>
            <Head title="Connect server" />
            <form
                onSubmit={submit}
                className="mx-auto flex w-full max-w-2xl flex-col gap-8 p-4 md:p-6"
            >
                <header className="space-y-1">
                    <h1 className="text-[26px] leading-tight font-semibold tracking-[-0.025em] md:text-[30px]">
                        <RevealText text="Connect a server" />
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Use a fresh Ubuntu 22.04, 24.04 or 26.04 server from any
                        provider. The panel logs in, installs the software you
                        pick below, and keeps the server ready for sites.
                    </p>
                </header>

                <Section title="Server">
                    <Field label="Name" error={errors.name} htmlFor="name">
                        <Input
                            id="name"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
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
                        <CollapsibleTrigger className="group flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
                            <ChevronRight
                                className="size-4 transition-transform group-data-[state=open]:rotate-90"
                                aria-hidden
                            />
                            SSH port and user
                        </CollapsibleTrigger>
                        <CollapsibleContent className="mt-4 grid gap-4 sm:grid-cols-2">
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
                </Section>

                <Section
                    title="Software"
                    description="Always installed: Nginx, Certbot for SSL, Supervisor, a firewall that allows only SSH and web traffic, fail2ban, and automatic security updates."
                >
                    <fieldset className="space-y-2">
                        <legend className="text-sm font-medium">
                            PHP versions
                        </legend>
                        <p className="text-sm text-muted-foreground">
                            Each site picks one of these. The newest one
                            selected is the default on the command line.
                            Composer and WP-CLI come with PHP.
                        </p>
                        <div className="flex flex-wrap gap-2 pt-1">
                            {phpVersions.map((version) => {
                                const checked = data.php.includes(version);

                                return (
                                    <label
                                        key={version}
                                        className={cn(
                                            'flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 font-mono text-sm transition-colors has-focus-visible:ring-2 has-focus-visible:ring-ring',
                                            checked
                                                ? 'border-primary bg-primary/5'
                                                : 'hover:bg-muted/50',
                                        )}
                                    >
                                        <Checkbox
                                            checked={checked}
                                            onCheckedChange={(on) =>
                                                togglePhp(version, on === true)
                                            }
                                        />
                                        {version}
                                    </label>
                                );
                            })}
                        </div>
                        <InputError message={errors.php} />
                    </fieldset>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <SoftwareToggle
                            checked={data.node}
                            onChange={(on) => setData('node', on)}
                            title={`Node.js ${nodeMajor}`}
                            description="For building frontends and running Node apps."
                        />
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
                </Section>

                <div className="flex flex-col-reverse items-stretch gap-3 border-t pt-6 sm:flex-row sm:items-center sm:justify-between">
                    <p
                        className="text-sm text-muted-foreground"
                        aria-live="polite"
                    >
                        {processing
                            ? 'Logging in and checking the server. This takes a few seconds.'
                            : 'Setup usually takes 3–10 minutes after connecting.'}
                    </p>
                    <Button type="submit" disabled={processing} size="lg">
                        {processing ? <Spinner /> : <Plug aria-hidden />}
                        {processing ? 'Connecting…' : 'Connect server'}
                    </Button>
                </div>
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

function Section({
    title,
    description,
    children,
}: Readonly<{ title: string; description?: string; children: ReactNode }>) {
    return (
        <section className="space-y-5">
            <div className="space-y-1">
                <h2 className="font-medium">{title}</h2>
                {description && (
                    <p className="text-sm text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            {children}
        </section>
    );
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
        <div className="grid gap-2">
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {hint && !error && (
                <p className="text-sm text-muted-foreground">{hint}</p>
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
                'flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition-colors has-focus-visible:ring-2 has-focus-visible:ring-ring',
                checked ? 'border-primary bg-primary/5' : 'hover:bg-muted/50',
            )}
        >
            <Checkbox
                checked={checked}
                onCheckedChange={(on) => onChange(on === true)}
                className="mt-0.5"
            />
            <span className="space-y-0.5">
                <span className="block text-sm font-medium">{title}</span>
                <span className="block text-sm text-muted-foreground">
                    {description}
                </span>
            </span>
        </label>
    );
}

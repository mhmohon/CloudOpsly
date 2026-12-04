import { Head, router, useForm } from '@inertiajs/react';
import { Check, ExternalLink, Unplug } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { Panel } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { FormFoot } from '@/layouts/settings/layout';
import { destroy, edit, update } from '@/routes/dns';

type Provider = 'cloudflare' | 'hostinger' | 'namecheap';

type Props = {
    cloudflare: boolean;
    hostinger: boolean;
    namecheap: { api_user: string; client_ip: string } | null;
    urls: Record<Provider, string>;
    /** The panel's public IPv4 address, for Namecheap's whitelist. Loaded after the page. */
    panelIp?: string | null;
};

export default function DnsSettings({
    cloudflare,
    hostinger,
    namecheap,
    urls,
    panelIp,
}: Readonly<Props>) {
    return (
        <>
            <Head title="DNS" />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <TokenPanel
                    provider="cloudflare"
                    label="Cloudflare"
                    connected={cloudflare}
                    description="With a Cloudflare API token, Update DNS on a site sets its A records for you, and shows where a proxied domain really goes."
                />
                <Steps
                    title="Make a Cloudflare token"
                    description="It only needs to edit DNS, nothing else on the account"
                    url={urls.cloudflare}
                    link="Open API Tokens"
                >
                    <li>
                        In Cloudflare, open My Profile → API Tokens → Create
                        Token.
                    </li>
                    <li>
                        Use the <b>Edit zone DNS</b> template.
                    </li>
                    <li>
                        Under Zone Resources, pick the domains the panel may
                        change, or All zones.
                    </li>
                    <li>Create it, copy the token and paste it here.</li>
                </Steps>

                <TokenPanel
                    provider="hostinger"
                    label="Hostinger"
                    connected={hostinger}
                    description="For domains whose DNS is at Hostinger. Update DNS sets the site's A records there and leaves the domain's other records, such as mail, alone."
                />
                <Steps
                    title="Make a Hostinger token"
                    description="Hostinger tokens can do everything your account can, so give it an expiry date"
                    url={urls.hostinger}
                    link="Open API tokens"
                >
                    <li>In hPanel, open Dev tools → API → API tokens.</li>
                    <li>Click New token, name it and pick an expiry date.</li>
                    <li>
                        Generate it, then copy the token straight away: it is
                        shown only once.
                    </li>
                    <li>
                        The domain needs DNS settings in that account. If it is
                        registered elsewhere, add it under Domains → Add domain
                        first.
                    </li>
                </Steps>

                <NamecheapPanel connected={namecheap} panelIp={panelIp} />
                <Steps
                    title="Turn on Namecheap's API"
                    description="Namecheap only allows it for accounts with 20 domains, a $50 balance, or $50 spent in the last two years"
                    url={urls.namecheap}
                    link="Open API Access"
                >
                    <li>
                        In Namecheap, open Profile → Tools → Namecheap API
                        Access, and turn it on.
                    </li>
                    <li>Copy the API key, and your Namecheap username.</li>
                    <li>
                        Under Whitelisted IPs, add the panel&rsquo;s address
                        shown in the form. Namecheap refuses every call from any
                        other address.
                    </li>
                    <li>
                        Namecheap can also move a domain back to its own DNS
                        when the nameservers it points to don&rsquo;t answer.
                    </li>
                </Steps>
            </div>
        </>
    );
}

/** A provider that needs one API token: Cloudflare and Hostinger. */
function TokenPanel({
    provider,
    label,
    connected,
    description,
}: Readonly<{
    provider: 'cloudflare' | 'hostinger';
    label: string;
    connected: boolean;
    description: string;
}>) {
    const field = `${provider}_token` as const;
    const form = useForm<Record<string, string>>({ [field]: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(update(provider).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    return (
        <Panel
            title={label}
            description={description}
            className="xl:col-span-8"
            action={<Status connected={connected} />}
        >
            <form onSubmit={submit}>
                <div className="grid gap-2">
                    <Label htmlFor={field}>API token</Label>
                    <Input
                        id={field}
                        type="password"
                        value={form.data[field]}
                        onChange={(e) =>
                            form.setData(field, e.target.value.trim())
                        }
                        placeholder={
                            connected
                                ? 'Saved. Paste a new token to replace it.'
                                : 'Paste the token'
                        }
                        autoComplete="off"
                        spellCheck={false}
                        className="font-mono"
                    />
                    <InputError message={form.errors[field]} />
                </div>

                <Foot
                    provider={provider}
                    label={label}
                    connected={connected}
                    processing={form.processing}
                    disabled={form.data[field] === ''}
                    saveLabel={connected ? 'Replace token' : 'Connect'}
                />
            </form>
        </Panel>
    );
}

function NamecheapPanel({
    connected,
    panelIp,
}: Readonly<{
    connected: Props['namecheap'];
    panelIp: Props['panelIp'];
}>) {
    const form = useForm({
        api_user: connected?.api_user ?? '',
        api_key: '',
        client_ip: connected?.client_ip ?? '',
    });
    const clientIp = form.data.client_ip || panelIp || '';

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((data) => ({ ...data, client_ip: clientIp }));
        form.put(update('namecheap').url, {
            preserveScroll: true,
            onSuccess: () => form.reset('api_key'),
        });
    }

    return (
        <Panel
            title="Namecheap"
            description="For domains registered at Namecheap. Update DNS sets the site's A records and keeps every other record, such as mail."
            className="xl:col-span-8"
            action={<Status connected={connected !== null} />}
        >
            <form onSubmit={submit} className="grid gap-4">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="api_user">Username</Label>
                        <Input
                            id="api_user"
                            value={form.data.api_user}
                            onChange={(e) =>
                                form.setData('api_user', e.target.value.trim())
                            }
                            autoComplete="off"
                            spellCheck={false}
                        />
                        <InputError message={form.errors.api_user} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="client_ip">
                            The panel&rsquo;s address, to whitelist
                        </Label>
                        <Input
                            id="client_ip"
                            value={clientIp}
                            onChange={(e) =>
                                form.setData('client_ip', e.target.value.trim())
                            }
                            placeholder={
                                panelIp === undefined ? 'Finding it…' : 'IPv4'
                            }
                            autoComplete="off"
                            spellCheck={false}
                            className="font-mono"
                        />
                        <InputError message={form.errors.client_ip} />
                    </div>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="api_key">API key</Label>
                    <Input
                        id="api_key"
                        type="password"
                        value={form.data.api_key}
                        onChange={(e) =>
                            form.setData('api_key', e.target.value.trim())
                        }
                        placeholder={
                            connected
                                ? 'Saved. Paste the key again to change anything.'
                                : 'Paste the API key'
                        }
                        autoComplete="off"
                        spellCheck={false}
                        className="font-mono"
                    />
                    <InputError message={form.errors.api_key} />
                </div>

                <Foot
                    provider="namecheap"
                    label="Namecheap"
                    connected={connected !== null}
                    processing={form.processing}
                    disabled={
                        form.data.api_user === '' ||
                        form.data.api_key === '' ||
                        clientIp === ''
                    }
                    saveLabel={connected ? 'Save' : 'Connect'}
                />
            </form>
        </Panel>
    );
}

function Foot({
    provider,
    label,
    connected,
    processing,
    disabled,
    saveLabel,
}: Readonly<{
    provider: Provider;
    label: string;
    connected: boolean;
    processing: boolean;
    disabled: boolean;
    saveLabel: string;
}>) {
    return (
        <FormFoot
            status={
                processing
                    ? `Checking with ${label}…`
                    : 'Checked before it is saved, and stored encrypted.'
            }
        >
            {connected && (
                <Button
                    type="button"
                    variant="ghost"
                    onClick={() =>
                        router.delete(destroy(provider).url, {
                            preserveScroll: true,
                        })
                    }
                >
                    <Unplug />
                    Disconnect
                </Button>
            )}
            <Button type="submit" disabled={processing || disabled}>
                {processing ? <Spinner /> : <Check />}
                {saveLabel}
            </Button>
        </FormFoot>
    );
}

function Status({ connected }: Readonly<{ connected: boolean }>) {
    return connected ? (
        <Tag tone="ok">Connected</Tag>
    ) : (
        <Tag tone="muted">Not connected</Tag>
    );
}

function Steps({
    title,
    description,
    url,
    link,
    children,
}: Readonly<{
    title: string;
    description: string;
    url: string;
    link: string;
    children: ReactNode;
}>) {
    return (
        <Panel
            title={title}
            description={description}
            className="xl:col-span-4"
        >
            <ol className="list-decimal space-y-2 pl-4 text-[13px] text-secondary-foreground">
                {children}
            </ol>
            <Button type="button" variant="outline" className="mt-4" asChild>
                <a href={url} target="_blank" rel="noreferrer">
                    <ExternalLink />
                    {link}
                </a>
            </Button>
        </Panel>
    );
}

DnsSettings.layout = {
    breadcrumbs: [{ title: 'DNS', href: edit() }],
};

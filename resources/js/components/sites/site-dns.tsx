import { Link, router } from '@inertiajs/react';
import {
    ArrowRight,
    Check,
    Cloud,
    Copy,
    ExternalLink,
    Globe,
    Minus,
    Plus,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { Switch } from '@/layouts/settings/layout';
import { requestJson } from '@/lib/json';
import { edit as dnsSettings } from '@/routes/dns';
import { show as showDns, update as updateDns } from '@/routes/sites/dns';

export type DnsStatus = 'here' | 'mixed' | 'proxied' | 'elsewhere' | 'none';

export type SiteDnsInfo = {
    addresses: string[];
    points_here: boolean;
    status: DnsStatus | null;
    aaaa: string[];
    host: {
        zone: string;
        nameservers: string[];
        name: string | null;
        url: string | null;
    } | null;
    cloudflare_connected: boolean;
};

type DnsSite = {
    id: number;
    domain: string;
    aliases: string[];
    server_ip: string;
};

type Change = {
    action: 'create' | 'update' | 'delete';
    type: string;
    content: string;
    from?: string;
};

type Plan = {
    name: string;
    zone: string | null;
    records: { type: string; content: string; proxied: boolean }[];
    proxied: boolean;
    points_here: boolean;
    changes: Change[];
    error: string | null;
};

/**
 * What the domain's DNS says, in a sentence, and who hosts it.
 */
export function DnsSummary({
    dns,
    site,
}: Readonly<{ dns: SiteDnsInfo; site: DnsSite }>) {
    const others = dns.addresses.filter((a) => a !== site.server_ip);

    return (
        <div className="space-y-1">
            {dns.status === 'here' ? (
                <span className="inline-flex items-center gap-1 text-ok">
                    <Check className="size-4" aria-hidden /> Points to this
                    server
                </span>
            ) : dns.status === 'proxied' ? (
                <span className="text-muted-foreground">
                    <span className="font-medium text-foreground">
                        Behind Cloudflare&rsquo;s proxy.
                    </span>{' '}
                    {dns.cloudflare_connected
                        ? 'Update DNS shows where Cloudflare sends visitors.'
                        : `Its A record there should be ${site.server_ip}.`}
                </span>
            ) : dns.status === 'mixed' ? (
                <span className="text-warn">
                    Points to this server and also to {others.join(', ')}, so
                    some visitors go elsewhere. Remove the other record.
                </span>
            ) : dns.status === 'elsewhere' ? (
                <span className="text-muted-foreground">
                    Points to {others.join(', ')}, not this server. Change the A
                    record to {site.server_ip}.
                </span>
            ) : (
                <span className="text-muted-foreground">
                    No A record yet. Add one for {site.server_ip}.
                </span>
            )}
            <HostLine dns={dns} />
        </div>
    );
}

function HostLine({ dns }: Readonly<{ dns: SiteDnsInfo }>) {
    if (dns.host === null) {
        return null;
    }

    return (
        <p className="text-[12.5px] text-muted-foreground">
            DNS is hosted at{' '}
            {dns.host.url ? (
                <a
                    href={dns.host.url}
                    target="_blank"
                    rel="noreferrer"
                    className="inline-flex items-center gap-0.5 font-medium text-foreground underline decoration-border underline-offset-2 hover:decoration-foreground"
                >
                    {dns.host.name}
                    <ExternalLink className="size-3" aria-hidden />
                </a>
            ) : (
                <span
                    className="font-mono text-[11.5px]"
                    title={dns.host.nameservers.join(', ')}
                >
                    {dns.host.nameservers[0] ?? dns.host.zone}
                </span>
            )}
        </p>
    );
}

/**
 * Points the domain at the server: through Cloudflare's API when it is connected,
 * otherwise the records to add by hand, with a link to the DNS host.
 */
export function UpdateDnsButton({
    dns,
    site,
}: Readonly<{ dns: SiteDnsInfo; site: DnsSite }>) {
    const [open, setOpen] = useState(false);
    const isAdmin = useIsAdmin();
    const onCloudflare = dns.host?.name === 'Cloudflare';
    const automatic = dns.cloudflare_connected && (onCloudflare || !dns.host);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    className="text-foreground"
                >
                    <Globe aria-hidden />
                    Update DNS
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        Point {site.domain} to this server
                    </DialogTitle>
                    <DialogDescription>
                        Visitors reach the site once its A record is{' '}
                        {site.server_ip}.
                    </DialogDescription>
                </DialogHeader>
                {open &&
                    (automatic && isAdmin ? (
                        <CloudflareUpdate
                            site={site}
                            onDone={() => setOpen(false)}
                        />
                    ) : (
                        <ManualRecords
                            dns={dns}
                            site={site}
                            offerCloudflare={onCloudflare && isAdmin}
                            needsAdmin={automatic && !isAdmin}
                        />
                    ))}
            </DialogContent>
        </Dialog>
    );
}

function CloudflareUpdate({
    site,
    onDone,
}: Readonly<{ site: DnsSite; onDone: () => void }>) {
    const [plans, setPlans] = useState<Plan[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [proxied, setProxied] = useState<boolean | null>(null);
    const [saving, setSaving] = useState(false);

    async function load() {
        setError(null);

        try {
            const result = await requestJson<{ plans: Plan[] }>(
                showDns(site.id).url,
            );
            setPlans(result.plans);
            setProxied(result.plans[0]?.proxied ?? false);
        } catch (e) {
            setError(e instanceof Error ? e.message : 'Cloudflare failed.');
        }
    }

    useEffect(() => {
        void load();
        // Loaded once each time the dialog opens.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    async function apply() {
        setSaving(true);
        setError(null);

        try {
            await requestJson(updateDns(site.id).url, {
                method: 'PUT',
                body: JSON.stringify({ proxied }),
            });
            onDone();
            router.reload();
        } catch (e) {
            setError(e instanceof Error ? e.message : 'Cloudflare failed.');
        } finally {
            setSaving(false);
        }
    }

    if (plans === null && error === null) {
        return (
            <p className="flex items-center gap-2 text-[13px] text-muted-foreground">
                <Spinner /> Reading the records on Cloudflare…
            </p>
        );
    }

    const blocked = plans?.some((p) => p.error !== null) ?? false;
    // The switch can change the proxy too, so a plan is only "done" if it matches it.
    const pending =
        plans?.some(
            (p) =>
                p.changes.length > 0 ||
                (p.records.length > 0 && p.proxied !== proxied),
        ) ?? false;

    return (
        <div className="space-y-4">
            {plans?.map((plan) => (
                <PlanCard
                    key={plan.name}
                    plan={plan}
                    ip={site.server_ip}
                    proxied={proxied ?? plan.proxied}
                />
            ))}

            {plans && !blocked && (
                <div className="flex items-center gap-3 rounded-[11px] bg-secondary px-3.5 py-3 shadow-[inset_0_0_0_1px_var(--border)]">
                    <Cloud
                        className="size-4 shrink-0 text-muted-foreground"
                        aria-hidden
                    />
                    <div className="min-w-0 flex-1">
                        <label
                            htmlFor="cf-proxied"
                            className="block text-[13.5px] font-semibold"
                        >
                            Cloudflare proxy
                        </label>
                        <p className="text-[12.5px] text-muted-foreground">
                            On: visitors go through Cloudflare, which hides the
                            server&rsquo;s address. Off: DNS only, they reach
                            the server directly. HTTPS works either way.
                        </p>
                    </div>
                    <Switch
                        id="cf-proxied"
                        checked={proxied ?? false}
                        onCheckedChange={setProxied}
                    />
                </div>
            )}

            {error && (
                <p
                    className="rounded-[11px] bg-err-tint px-3.5 py-2.5 text-[13px] text-err"
                    role="alert"
                >
                    {error}
                </p>
            )}

            <DialogFooter>
                {error && plans === null ? (
                    <Button type="button" variant="outline" onClick={load}>
                        Try again
                    </Button>
                ) : (
                    <Button
                        type="button"
                        onClick={apply}
                        disabled={saving || blocked || !pending}
                    >
                        {saving ? <Spinner /> : <Check />}
                        {pending
                            ? 'Update on Cloudflare'
                            : 'Already up to date'}
                    </Button>
                )}
            </DialogFooter>
        </div>
    );
}

function PlanCard({
    plan,
    ip,
    proxied,
}: Readonly<{ plan: Plan; ip: string; proxied: boolean }>) {
    return (
        <section className="rounded-[12px] p-4 shadow-[inset_0_0_0_1px_var(--border)]">
            <header className="mb-2.5 flex flex-wrap items-center gap-2">
                <span className="font-mono text-[13px] font-semibold break-all">
                    {plan.name}
                </span>
                {plan.error === null &&
                    (plan.points_here ? (
                        <Tag tone="ok">Points here</Tag>
                    ) : (
                        <Tag tone="warn">Needs a change</Tag>
                    ))}
            </header>

            {plan.error !== null ? (
                <p className="text-[13px] text-err">{plan.error}</p>
            ) : (
                <>
                    <p className="mb-1.5 text-[12px] font-medium tracking-wide text-muted-foreground uppercase">
                        On Cloudflare now
                    </p>
                    {plan.records.length === 0 ? (
                        <p className="text-[13px] text-muted-foreground">
                            No address records.
                        </p>
                    ) : (
                        <ul className="space-y-1 text-[13px]">
                            {plan.records.map((r) => (
                                <li
                                    key={r.type + r.content}
                                    className="flex flex-wrap items-center gap-2"
                                >
                                    <RecordType type={r.type} />
                                    <span className="font-mono text-xs break-all">
                                        {r.content}
                                    </span>
                                    {r.content === ip && (
                                        <span className="text-[12px] text-ok">
                                            this server
                                        </span>
                                    )}
                                    <span className="text-[12px] text-muted-foreground">
                                        {r.proxied ? 'proxied' : 'DNS only'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}

                    {plan.changes.length > 0 && (
                        <>
                            <p className="mt-3 mb-1.5 text-[12px] font-medium tracking-wide text-muted-foreground uppercase">
                                Will change
                            </p>
                            <ul className="space-y-1 text-[13px]">
                                {plan.changes.map((c, i) => (
                                    <li
                                        key={i}
                                        className="flex flex-wrap items-center gap-2"
                                    >
                                        {c.action === 'delete' ? (
                                            <Minus
                                                className="size-3.5 text-err"
                                                aria-label="Remove"
                                            />
                                        ) : (
                                            <Plus
                                                className="size-3.5 text-ok"
                                                aria-label={
                                                    c.action === 'create'
                                                        ? 'Add'
                                                        : 'Change'
                                                }
                                            />
                                        )}
                                        <RecordType type={c.type} />
                                        {c.action === 'update' &&
                                        c.from &&
                                        c.from !== c.content ? (
                                            <>
                                                <span className="font-mono text-xs text-muted-foreground line-through">
                                                    {c.from}
                                                </span>
                                                <ArrowRight
                                                    className="size-3.5 text-muted-foreground"
                                                    aria-hidden
                                                />
                                                <span className="font-mono text-xs">
                                                    {c.content}
                                                </span>
                                            </>
                                        ) : (
                                            <span
                                                className={
                                                    c.action === 'delete'
                                                        ? 'font-mono text-xs text-muted-foreground line-through'
                                                        : 'font-mono text-xs'
                                                }
                                            >
                                                {c.content}
                                            </span>
                                        )}
                                        {c.action !== 'delete' && (
                                            <span className="text-[12px] text-muted-foreground">
                                                {proxied
                                                    ? 'proxied'
                                                    : 'DNS only'}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                </>
            )}
        </section>
    );
}

function RecordType({ type }: Readonly<{ type: string }>) {
    return (
        <span className="inline-block min-w-[46px] rounded-[6px] bg-wash px-1.5 py-0.5 text-center font-mono text-[11px] font-semibold">
            {type}
        </span>
    );
}

/** The records to add by hand, at whichever company hosts the DNS. */
function ManualRecords({
    dns,
    site,
    offerCloudflare,
    needsAdmin,
}: Readonly<{
    dns: SiteDnsInfo;
    site: DnsSite;
    offerCloudflare: boolean;
    needsAdmin: boolean;
}>) {
    const [copied, copy] = useClipboard();
    const zone = dns.host?.zone ?? null;
    const names = [site.domain, ...site.aliases];
    // The Name field is relative to the domain at most DNS hosts: @ for the domain itself.
    const relative = (name: string) =>
        zone === null
            ? name
            : name === zone
              ? '@'
              : name.endsWith('.' + zone)
                ? name.slice(0, -(zone.length + 1))
                : name;

    return (
        <div className="space-y-4">
            {needsAdmin && (
                <p className="rounded-[11px] bg-info-tint px-3.5 py-2.5 text-[13px] text-info">
                    Cloudflare is connected: an owner or admin can update these
                    records from here in one click.
                </p>
            )}

            <p className="text-[13px] text-muted-foreground">
                {dns.host?.name
                    ? `Add these records at ${dns.host.name}, in the DNS settings for ${zone}.`
                    : 'Add these records where the domain’s DNS is managed, usually the company you bought it from.'}{' '}
                Remove any other A, AAAA or CNAME record with the same name.
            </p>

            <div className="overflow-x-auto rounded-[12px] shadow-[inset_0_0_0_1px_var(--border)]">
                <table className="w-full text-[13px]">
                    <thead>
                        <tr className="text-left text-[12px] text-muted-foreground">
                            <th className="px-3.5 py-2 font-medium">Type</th>
                            <th className="px-3.5 py-2 font-medium">Name</th>
                            <th className="px-3.5 py-2 font-medium">Value</th>
                            <th className="px-3.5 py-2 font-medium">
                                <span className="sr-only">Copy</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {names.map((name) => (
                            <tr key={name} className="border-t">
                                <td className="px-3.5 py-2">
                                    <RecordType type="A" />
                                </td>
                                <td className="px-3.5 py-2 font-mono text-xs break-all">
                                    {relative(name)}
                                </td>
                                <td className="px-3.5 py-2 font-mono text-xs">
                                    {site.server_ip}
                                </td>
                                <td className="px-2 py-1.5 text-right">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => copy(site.server_ip)}
                                        aria-label={`Copy ${site.server_ip}`}
                                    >
                                        {copied === site.server_ip ? (
                                            <Check />
                                        ) : (
                                            <Copy />
                                        )}
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {dns.aaaa.length > 0 && (
                <p className="text-[13px] text-warn">
                    The domain also has an AAAA (IPv6) record,{' '}
                    {dns.aaaa.join(', ')}. Remove it, or visitors on IPv6 go
                    there instead.
                </p>
            )}

            <DialogFooter className="gap-2 sm:justify-between">
                {offerCloudflare ? (
                    <Button type="button" variant="ghost" asChild>
                        <Link href={dnsSettings()}>
                            <Cloud />
                            Let the panel do it: connect Cloudflare
                        </Link>
                    </Button>
                ) : (
                    <span />
                )}
                {dns.host?.url && (
                    <Button type="button" variant="outline" asChild>
                        <a href={dns.host.url} target="_blank" rel="noreferrer">
                            <ExternalLink />
                            Open {dns.host.name}
                        </a>
                    </Button>
                )}
            </DialogFooter>
        </div>
    );
}

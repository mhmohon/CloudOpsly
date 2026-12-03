import { Head, Link } from '@inertiajs/react';
import { Plus, Server as ServerIcon } from 'lucide-react';
import Heading from '@/components/heading';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { ServerStatusBadge } from '@/components/server-status-badge';
import { Button } from '@/components/ui/button';
import { create, index, show } from '@/routes/servers';
import type { ServerListItem } from '@/types';
import { useMagnetic } from '@/hooks/use-magnetic';

export default function ServersIndex({
    servers,
}: Readonly<{ servers: ServerListItem[] }>) {
    const cta = useMagnetic<HTMLButtonElement>();
    const isAdmin = useIsAdmin();
    return (
        <>
            <Head title="Servers" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Servers"
                        description="Ubuntu servers the panel manages over SSH."
                    />
                    {isAdmin && servers.length > 0 && (
                        <Button asChild ref={cta}>
                            <Link href={create()}>
                                <Plus aria-hidden />
                                Connect server
                            </Link>
                        </Button>
                    )}
                </div>

                {servers.length === 0 ? (
                    <div className="flex flex-col items-center gap-3 rounded-xl border border-dashed px-6 py-16 text-center">
                        <ServerIcon
                            className="size-8 text-muted-foreground"
                            aria-hidden
                        />
                        <p className="font-medium">No servers yet</p>
                        <p className="max-w-md text-sm text-muted-foreground">
                            Create a fresh Ubuntu 26.04 or 24.04 server at any
                            provider, then connect it here with its IP address
                            and root password. The panel installs everything
                            sites need.
                        </p>
                        <Button asChild className="mt-2" hidden={!isAdmin}>
                            <Link href={create()}>
                                <Plus aria-hidden />
                                Connect your first server
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {servers.map((server) => (
                            <li key={server.id}>
                                <Link
                                    href={show(server.id)}
                                    className="flex h-full flex-col gap-3 rounded-xl border bg-card p-4 shadow-card transition-[background-color,box-shadow,transform] duration-300 ease-(--ease-out-soft) hover:-translate-y-0.5 hover:bg-accent/40 hover:shadow-card-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="truncate font-medium">
                                                {server.name}
                                            </p>
                                            <p className="font-mono text-xs text-muted-foreground">
                                                {server.ip_address}
                                            </p>
                                        </div>
                                        <ServerStatusBadge
                                            status={server.status}
                                        />
                                    </div>
                                    <p className="mt-auto text-xs text-muted-foreground">
                                        {[
                                            server.os_name,
                                            server.php.length > 0
                                                ? `PHP ${server.php.join(', ')}`
                                                : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') ||
                                            'Not provisioned yet'}
                                    </p>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

ServersIndex.layout = {
    breadcrumbs: [{ title: 'Servers', href: index() }],
};

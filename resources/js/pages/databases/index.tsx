import {
    Head,
    Link,
    router,
    useForm,
    usePage,
    usePoll,
} from '@inertiajs/react';
import {
    Check,
    Copy,
    Database as DatabaseIcon,
    Globe,
    KeyRound,
    Plus,
    Table2,
    Trash2,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useMemo, useState } from 'react';
import InputError from '@/components/input-error';
import { EmptyState } from '@/components/kit/empty-state';
import { FilterChips } from '@/components/kit/filter-chips';
import { KpiRow, KpiTile } from '@/components/kit/kpi-tile';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { DatabaseStatusBadge } from '@/components/status-badges';
import { Button } from '@/components/ui/button';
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
import { useClipboard } from '@/hooks/use-clipboard';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { useMagnetic } from '@/hooks/use-magnetic';
import {
    credentials,
    destroy,
    index,
    password,
    show,
    store,
} from '@/routes/databases';
import { show as showSite } from '@/routes/sites';
import type { DatabaseItem } from '@/types';

type ServerOption = {
    id: number;
    name: string;
    engines: { value: string; label: string }[];
};

function plural(n: number, word: string): string {
    return `${n} ${word}${n === 1 ? '' : 's'}`;
}

export default function DatabasesIndex({
    databases,
    servers,
}: Readonly<{ databases: DatabaseItem[]; servers: ServerOption[] }>) {
    const isAdmin = useIsAdmin();
    const { url } = usePage();
    // The top bar's "New database" links here with ?new=1 so the dialog opens straight away.
    const [openOnLoad] = useState(
        () => new URLSearchParams(url.split('?')[1] ?? '').get('new') === '1',
    );
    const [engine, setEngine] = useState<string>('all');
    const [serverId, setServerId] = useState<string>('all');
    const busy = databases.some(
        (d) => d.status === 'creating' || d.status === 'deleting',
    );
    const { start, stop } = usePoll(
        3000,
        { only: ['databases'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (busy) {
            start();
        } else {
            stop();
        }
    }, [busy, start, stop]);

    const engines = useMemo(() => {
        const seen = new Map<string, { label: string; count: number }>();

        for (const d of databases) {
            const entry = seen.get(d.engine) ?? {
                label: d.engine_label,
                count: 0,
            };
            entry.count++;
            seen.set(d.engine, entry);
        }

        return [...seen.entries()];
    }, [databases]);
    const serverCounts = useMemo(() => {
        const seen = new Map<number, { name: string; count: number }>();

        for (const d of databases) {
            const entry = seen.get(d.server.id) ?? {
                name: d.server.name,
                count: 0,
            };
            entry.count++;
            seen.set(d.server.id, entry);
        }

        return [...seen.entries()];
    }, [databases]);

    const rows = databases.filter(
        (d) =>
            (engine === 'all' || d.engine === engine) &&
            (serverId === 'all' || String(d.server.id) === serverId),
    );
    const ready = databases.filter((d) => d.status === 'active').length;
    const forSites = databases.filter((d) => d.site !== null).length;
    const count = (key: string) =>
        engines.find(([value]) => value === key)?.[1].count ?? 0;

    return (
        <>
            <Head title="Databases" />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title="Databases"
                    description="MySQL and PostgreSQL databases on your servers. Each has its own user."
                    actions={
                        <CreateDatabase
                            servers={servers}
                            defaultOpen={openOnLoad}
                        />
                    }
                />

                {databases.length === 0 ? (
                    <EmptyState icon={DatabaseIcon} title="No databases yet">
                        Sites get a database automatically when you create them.
                        You can also create one here for anything else.
                    </EmptyState>
                ) : (
                    <>
                        <KpiRow>
                            <KpiTile
                                tone="lime"
                                icon={DatabaseIcon}
                                label="Databases"
                                value={databases.length}
                                foot={
                                    ready === databases.length
                                        ? 'All ready'
                                        : `${ready} ready`
                                }
                            />
                            <KpiTile
                                tone="blue"
                                icon={Globe}
                                label="Used by a site"
                                value={forSites}
                                foot={`${databases.length - forSites} on their own`}
                            />
                            <KpiTile
                                tone="amber"
                                icon={DatabaseIcon}
                                label="MySQL"
                                value={count('mysql')}
                            />
                            <KpiTile
                                tone="green"
                                icon={DatabaseIcon}
                                label="PostgreSQL"
                                value={count('postgresql')}
                                foot={`On ${plural(serverCounts.length, 'server')}`}
                            />
                        </KpiRow>

                        {(engines.length > 1 || serverCounts.length > 1) && (
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                                {engines.length > 1 && (
                                    <FilterChips
                                        label="Filter by engine"
                                        value={engine}
                                        onChange={setEngine}
                                        options={[
                                            {
                                                value: 'all',
                                                label: 'All engines',
                                                count: databases.length,
                                            },
                                            ...engines.map(
                                                ([value, entry]) => ({
                                                    value,
                                                    label: entry.label,
                                                    count: entry.count,
                                                }),
                                            ),
                                        ]}
                                    />
                                )}
                                {serverCounts.length > 1 && (
                                    <FilterChips
                                        label="Filter by server"
                                        value={serverId}
                                        onChange={setServerId}
                                        options={[
                                            {
                                                value: 'all',
                                                label: 'All servers',
                                            },
                                            ...serverCounts.map(
                                                ([id, entry]) => ({
                                                    value: String(id),
                                                    label: entry.name,
                                                    count: entry.count,
                                                }),
                                            ),
                                        ]}
                                    />
                                )}
                                <span className="ml-auto text-[12.5px] text-muted-foreground">
                                    {plural(rows.length, 'database')}
                                </span>
                            </div>
                        )}

                        <Panel flush>
                            <div className="data-table-wrap">
                                <table className="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Database</th>
                                            <th scope="col">Server</th>
                                            <th scope="col">Used by</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">
                                                <span className="sr-only">
                                                    Actions
                                                </span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.length === 0 && (
                                            <tr>
                                                <td
                                                    colSpan={5}
                                                    className="text-center text-muted-foreground"
                                                >
                                                    No databases match these
                                                    filters.
                                                </td>
                                            </tr>
                                        )}
                                        {rows.map((database) => (
                                            <tr key={database.id}>
                                                <td>
                                                    <div className="flex min-w-0 items-center gap-3">
                                                        <Monogram
                                                            name={
                                                                database.engine
                                                            }
                                                            icon={DatabaseIcon}
                                                        />
                                                        <span className="grid min-w-0 leading-[1.3]">
                                                            {database.status ===
                                                            'active' ? (
                                                                <Link
                                                                    href={show(
                                                                        database.id,
                                                                    )}
                                                                    className="truncate font-mono text-[13px] font-semibold hover:text-lime-text"
                                                                >
                                                                    {
                                                                        database.name
                                                                    }
                                                                </Link>
                                                            ) : (
                                                                <b className="truncate font-mono text-[13px] font-semibold">
                                                                    {
                                                                        database.name
                                                                    }
                                                                </b>
                                                            )}
                                                            <small className="truncate text-[12px] text-muted-foreground">
                                                                {
                                                                    database.engine_label
                                                                }
                                                            </small>
                                                        </span>
                                                    </div>
                                                </td>
                                                <td className="whitespace-nowrap text-muted-foreground">
                                                    {database.server.name}
                                                </td>
                                                <td className="whitespace-nowrap">
                                                    {database.site ? (
                                                        <Link
                                                            href={showSite(
                                                                database.site
                                                                    .id,
                                                            )}
                                                            className="hover:text-lime-text"
                                                        >
                                                            {
                                                                database.site
                                                                    .domain
                                                            }
                                                        </Link>
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            —
                                                        </span>
                                                    )}
                                                </td>
                                                <td>
                                                    <DatabaseStatusBadge
                                                        status={database.status}
                                                    />
                                                </td>
                                                <td>
                                                    {database.status ===
                                                        'active' && (
                                                        <div className="flex justify-end gap-1">
                                                            <Button
                                                                asChild
                                                                size="sm"
                                                                variant="ghost"
                                                            >
                                                                <Link
                                                                    href={show(
                                                                        database.id,
                                                                    )}
                                                                >
                                                                    <Table2
                                                                        aria-hidden
                                                                    />
                                                                    Browse data
                                                                </Link>
                                                            </Button>
                                                            <Credentials
                                                                database={
                                                                    database
                                                                }
                                                            />
                                                            {isAdmin &&
                                                                database.site ===
                                                                    null && (
                                                                    <DeleteDatabase
                                                                        database={
                                                                            database
                                                                        }
                                                                    />
                                                                )}
                                                        </div>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <PanelFoot>
                                Databases only accept connections from their own
                                server. To use a desktop client such as
                                TablePlus, connect over SSH to the server with
                                your own SSH login, then to 127.0.0.1 with the
                                credentials below.
                            </PanelFoot>
                        </Panel>
                    </>
                )}
            </div>
        </>
    );
}

DatabasesIndex.layout = {
    breadcrumbs: [{ title: 'Databases', href: index() }],
};

function CreateDatabase({
    servers,
    defaultOpen,
}: Readonly<{ servers: ServerOption[]; defaultOpen: boolean }>) {
    const [open, setOpen] = useState(defaultOpen && servers.length > 0);
    const cta = useMagnetic<HTMLButtonElement>();
    const form = useForm({
        server_id: servers[0]?.id ?? 0,
        engine: servers[0]?.engines[0]?.value ?? 'mysql',
        name: '',
    });
    const server = servers.find((s) => s.id === form.data.server_id);

    function submit(event: FormEvent) {
        event.preventDefault();
        form.post(store().url, {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    }

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button ref={cta} disabled={servers.length === 0}>
                    <Plus aria-hidden />
                    New database
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-4">
                    <DialogHeader>
                        <DialogTitle>New database</DialogTitle>
                        <DialogDescription>
                            A user with the same name and a generated password
                            is created with it.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="db_server">Server</Label>
                        <NativeSelect
                            id="db_server"
                            value={form.data.server_id}
                            onChange={(e) => {
                                const next = servers.find(
                                    (s) => s.id === Number(e.target.value),
                                );
                                form.setData({
                                    ...form.data,
                                    server_id: Number(e.target.value),
                                    engine: next?.engines[0]?.value ?? 'mysql',
                                });
                            }}
                        >
                            {servers.map((s) => (
                                <option key={s.id} value={s.id}>
                                    {s.name}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={form.errors.server_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="db_engine">Engine</Label>
                        <NativeSelect
                            id="db_engine"
                            value={form.data.engine}
                            onChange={(e) =>
                                form.setData('engine', e.target.value)
                            }
                        >
                            {(server?.engines ?? []).map((e) => (
                                <option key={e.value} value={e.value}>
                                    {e.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={form.errors.engine} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="db_name">Name</Label>
                        <Input
                            id="db_name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData(
                                    'name',
                                    e.target.value.toLowerCase(),
                                )
                            }
                            className="font-mono"
                            placeholder="analytics"
                            autoComplete="off"
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={form.processing || form.data.name === ''}
                        >
                            {form.processing && <Spinner />}
                            Create
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

type Secrets = {
    host: string;
    port: number;
    database: string;
    username: string;
    password: string;
    ssh: string;
};

function Credentials({ database }: Readonly<{ database: DatabaseItem }>) {
    const [secrets, setSecrets] = useState<Secrets | null>(null);
    const [copied, copy] = useClipboard();

    async function load() {
        const response = await fetch(credentials(database.id).url, {
            headers: { Accept: 'application/json' },
        });
        setSecrets(await response.json());
    }

    return (
        <Dialog onOpenChange={(open) => (open ? load() : setSecrets(null))}>
            <DialogTrigger asChild>
                <Button variant="ghost" size="sm">
                    <KeyRound aria-hidden />
                    Credentials
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{database.name}</DialogTitle>
                    <DialogDescription>
                        {database.engine_label} on {database.server.name}.
                        Reachable only from the server itself.
                    </DialogDescription>
                </DialogHeader>
                {secrets === null ? (
                    <p className="flex items-center gap-2 text-sm">
                        <Spinner /> Loading…
                    </p>
                ) : (
                    <dl className="grid grid-cols-[6rem_1fr_auto] items-center gap-x-3 gap-y-1 rounded-[14px] bg-secondary px-3.5 py-2.5 text-sm shadow-[inset_0_0_0_1px_var(--border)]">
                        {(
                            [
                                ['Host', secrets.host],
                                ['Port', String(secrets.port)],
                                ['Database', secrets.database],
                                ['Username', secrets.username],
                                ['Password', secrets.password],
                                ['SSH host', secrets.ssh],
                            ] as const
                        ).map(([label, value]) => (
                            <div key={label} className="contents">
                                <dt className="text-muted-foreground">
                                    {label}
                                </dt>
                                <dd className="font-mono text-xs break-all">
                                    {value}
                                </dd>
                                <button
                                    type="button"
                                    onClick={() => copy(value)}
                                    aria-label={`Copy ${label}`}
                                    className="grid size-8 place-items-center rounded-[8px] text-muted-foreground hover:bg-wash hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    {copied === value ? (
                                        <Check className="size-3.5" />
                                    ) : (
                                        <Copy className="size-3.5" />
                                    )}
                                </button>
                            </div>
                        ))}
                    </dl>
                )}
                <DialogFooter>
                    <Button
                        variant="outline"
                        onClick={() => {
                            if (
                                window.confirm(
                                    database.site
                                        ? `Generate a new password? ${database.site.domain} is updated to use it.`
                                        : 'Generate a new password? Anything using the old one stops working.',
                                )
                            ) {
                                router.post(
                                    password(database.id).url,
                                    {},
                                    { preserveScroll: true },
                                );
                            }
                        }}
                    >
                        Reset password
                    </Button>
                    <DialogClose asChild>
                        <Button>Done</Button>
                    </DialogClose>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function DeleteDatabase({ database }: Readonly<{ database: DatabaseItem }>) {
    const [open, setOpen] = useState(false);
    const form = useForm({ confirm_name: '' });

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.reset();
                form.clearErrors();
            }}
        >
            <DialogTrigger asChild>
                <Button
                    variant="ghost"
                    size="sm"
                    aria-label={`Delete ${database.name}`}
                    className="text-destructive"
                >
                    <Trash2 aria-hidden />
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.delete(destroy(database.id).url, {
                            preserveScroll: true,
                            onSuccess: () => setOpen(false),
                        });
                    }}
                    className="space-y-4"
                >
                    <DialogHeader>
                        <DialogTitle>Delete {database.name}?</DialogTitle>
                        <DialogDescription>
                            The database, its user and all its data are deleted
                            from the server. This cannot be undone.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`confirm-${database.id}`}>
                            Type{' '}
                            <span className="font-mono">{database.name}</span>{' '}
                            to confirm
                        </Label>
                        <Input
                            id={`confirm-${database.id}`}
                            value={form.data.confirm_name}
                            onChange={(e) =>
                                form.setData('confirm_name', e.target.value)
                            }
                            autoComplete="off"
                        />
                        <InputError message={form.errors.confirm_name} />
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
                                form.data.confirm_name !== database.name
                            }
                        >
                            {form.processing && <Spinner />}
                            Delete database
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

import { Head, Link, router, useForm, usePoll } from '@inertiajs/react';
import {
    Check,
    Copy,
    Database as DatabaseIcon,
    KeyRound,
    Plus,
    Table2,
    Trash2,
} from 'lucide-react';
import type { FormEvent } from 'react';
import { useEffect, useState } from 'react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { useIsAdmin } from '@/hooks/use-is-admin';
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

export default function DatabasesIndex({
    databases,
    servers,
}: Readonly<{ databases: DatabaseItem[]; servers: ServerOption[] }>) {
    const isAdmin = useIsAdmin();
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

    return (
        <>
            <Head title="Databases" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <Heading
                        title="Databases"
                        description="MySQL and PostgreSQL databases on your servers. Each has its own user."
                    />
                    <CreateDatabase servers={servers} />
                </div>

                {databases.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed px-6 py-16 text-center">
                        <DatabaseIcon
                            className="size-8 text-muted-foreground"
                            aria-hidden
                        />
                        <p className="font-medium">No databases yet</p>
                        <p className="max-w-md text-sm text-muted-foreground">
                            Sites get a database automatically when you create
                            them. You can also create one here for anything
                            else.
                        </p>
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card shadow-card">
                        <table className="w-full text-sm">
                            <thead className="border-b bg-muted/40 text-left text-xs text-muted-foreground">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Database
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Server
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Used by
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Status
                                    </th>
                                    <th scope="col" className="px-4 py-2.5">
                                        <span className="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {databases.map((database) => (
                                    <tr key={database.id}>
                                        <td className="px-4 py-3">
                                            {database.status === 'active' ? (
                                                <Link
                                                    href={show(database.id)}
                                                    className="font-mono text-xs font-medium hover:underline"
                                                >
                                                    {database.name}
                                                </Link>
                                            ) : (
                                                <p className="font-mono text-xs font-medium">
                                                    {database.name}
                                                </p>
                                            )}
                                            <p className="text-xs text-muted-foreground">
                                                {database.engine_label}
                                            </p>
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {database.server.name}
                                        </td>
                                        <td className="px-4 py-3">
                                            {database.site ? (
                                                <Link
                                                    href={showSite(
                                                        database.site.id,
                                                    )}
                                                    className="hover:underline"
                                                >
                                                    {database.site.domain}
                                                </Link>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <DatabaseStatusBadge
                                                status={database.status}
                                            />
                                        </td>
                                        <td className="px-4 py-3">
                                            {database.status === 'active' && (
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
                                                        database={database}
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
                )}

                <p className="text-sm text-muted-foreground">
                    Databases only accept connections from their own server. To
                    use a desktop client such as TablePlus, connect over SSH to
                    the server with your own SSH login, then to 127.0.0.1 with
                    the credentials below.
                </p>
            </div>
        </>
    );
}

DatabasesIndex.layout = {
    breadcrumbs: [{ title: 'Databases', href: index() }],
};

function CreateDatabase({ servers }: Readonly<{ servers: ServerOption[] }>) {
    const [open, setOpen] = useState(false);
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
                <Button disabled={servers.length === 0}>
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
                    <dl className="grid grid-cols-[6rem_1fr_auto] items-center gap-x-3 gap-y-2 text-sm">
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
                                    className="rounded p-1 hover:bg-muted"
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

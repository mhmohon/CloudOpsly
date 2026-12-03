import { Head, Link } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    KeyRound,
    Play,
    RotateCw,
    Table2,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { EmptyState } from '@/components/kit/empty-state';
import { PageHeader } from '@/components/kit/page-header';
import { Panel } from '@/components/kit/panel';
import { DatabaseStatusBadge } from '@/components/status-badges';
import { TabBar } from '@/components/tab-bar';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import {
    index,
    query as queryRoute,
    rows as rowsRoute,
    tables as tablesRoute,
} from '@/routes/databases';
import { show as showSite } from '@/routes/sites';

type DatabaseInfo = {
    id: number;
    name: string;
    engine: string;
    engine_label: string;
    status: string;
    server: { id: number; name: string; ip_address: string };
    site: { id: number; domain: string } | null;
};

type TableInfo = { name: string; rows: number | null; bytes: number };

type Column = { name: string; type: string; primary: boolean };

type RowsPage = {
    columns: Column[];
    rows: (string | null)[][];
    page: number;
    has_more: boolean;
    ordered_by: string | null;
};

async function getJson<T>(url: string, signal: AbortSignal): Promise<T> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        signal,
    });
    const body = await response.json();

    if (!response.ok) {
        throw new Error(body.message ?? 'Could not read the database.');
    }

    return body as T;
}

function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB', 'TB'];
    let value = bytes / 1024;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }

    return `${value < 10 ? value.toFixed(1) : Math.round(value)} ${units[unit]}`;
}

function formatRows(rows: number | null): string {
    return rows === null ? '—' : `≈ ${rows.toLocaleString()}`;
}

export default function DatabaseShow({
    database,
    pageSize,
}: Readonly<{ database: DatabaseInfo; pageSize: number }>) {
    const [tables, setTables] = useState<TableInfo[] | null>(null);
    const [tablesError, setTablesError] = useState<string | null>(null);
    const [reload, setReload] = useState(0);
    const [filter, setFilter] = useState('');
    const [selected, setSelected] = useState<string | null>(null);
    const [view, setView] = useState<'tables' | 'sql'>('tables');
    const ready = database.status === 'active';

    useEffect(() => {
        if (!ready) {
            return;
        }

        const controller = new AbortController();
        setTablesError(null);

        getJson<{ tables: TableInfo[] }>(
            tablesRoute(database.id).url,
            controller.signal,
        )
            .then((body) => {
                setTables(body.tables);
                setSelected(
                    (current) =>
                        current ??
                        body.tables.find((t) => t.name === 'users')?.name ??
                        body.tables[0]?.name ??
                        null,
                );
            })
            .catch((e: Error) => {
                if (e.name !== 'AbortError') {
                    setTablesError(e.message);
                }
            });

        return () => controller.abort();
    }, [database.id, ready, reload]);

    const visible = useMemo(
        () =>
            (tables ?? []).filter((t) =>
                t.name.toLowerCase().includes(filter.trim().toLowerCase()),
            ),
        [tables, filter],
    );

    return (
        <>
            <Head title={database.name} />
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title={database.name}
                    eyebrow={<DatabaseStatusBadge status={database.status} />}
                    description={
                        <>
                            {database.engine_label} on {database.server.name}
                            {database.site && (
                                <>
                                    {' · used by '}
                                    <Link
                                        href={showSite(database.site.id)}
                                        className="font-semibold text-lime-text hover:underline"
                                    >
                                        {database.site.domain}
                                    </Link>
                                </>
                            )}
                        </>
                    }
                    actions={
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setReload((n) => n + 1)}
                            disabled={!ready}
                        >
                            <RotateCw aria-hidden />
                            Refresh
                        </Button>
                    }
                />

                <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Fact label="Engine">{database.engine_label}</Fact>
                    <Fact label="Server">
                        {database.server.name}
                        <span className="ml-2 font-mono text-[12px] font-normal text-muted-foreground">
                            {database.server.ip_address}
                        </span>
                    </Fact>
                    <Fact label="Used by">
                        {database.site ? (
                            <Link
                                href={showSite(database.site.id)}
                                className="hover:text-lime-text"
                            >
                                {database.site.domain}
                            </Link>
                        ) : (
                            <span className="text-muted-foreground">—</span>
                        )}
                    </Fact>
                    <Fact label="Tables">
                        {tables === null ? (
                            <span className="text-muted-foreground">—</span>
                        ) : (
                            tables.length.toLocaleString()
                        )}
                    </Fact>
                </dl>

                <div className="flex flex-col gap-2">
                    <TabBar
                        label="View"
                        value={view}
                        onChange={(next) => ready && setView(next)}
                        tabs={[
                            ['tables', 'Tables', tables?.length],
                            ['sql', 'SQL query'],
                        ]}
                    />
                    <p className="text-[12.5px] text-muted-foreground">
                        Read live from the server, read-only. Nothing here can
                        change the data.
                    </p>
                </div>

                {ready && view === 'sql' ? (
                    <SqlQuery database={database} />
                ) : !ready ? (
                    <Panel>
                        <p className="text-sm text-muted-foreground">
                            This database is {database.status}. Its data can be
                            browsed once it is active.
                        </p>
                    </Panel>
                ) : tablesError ? (
                    <Panel>
                        <p className="text-sm text-err">{tablesError}</p>
                    </Panel>
                ) : tables === null ? (
                    <Panel>
                        <p className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Spinner /> Reading the tables…
                        </p>
                    </Panel>
                ) : tables.length === 0 ? (
                    <EmptyState icon={Table2} title="No tables yet">
                        The database is empty. For a Laravel site, tables appear
                        once its migrations have run.
                    </EmptyState>
                ) : (
                    <div className="grid min-w-0 grid-cols-1 gap-4 lg:grid-cols-[17rem_minmax(0,1fr)]">
                        {/* On small screens a select takes the place of the list. */}
                        <div className="lg:hidden">
                            <Label htmlFor="table-select" className="sr-only">
                                Table
                            </Label>
                            <NativeSelect
                                id="table-select"
                                value={selected ?? ''}
                                onChange={(e) => setSelected(e.target.value)}
                            >
                                {tables.map((t) => (
                                    <option key={t.name} value={t.name}>
                                        {t.name} ({formatRows(t.rows)})
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>

                        <Panel
                            title="Tables"
                            action={
                                <span className="text-[12.5px] text-muted-foreground tabular-nums">
                                    {tables.length}
                                </span>
                            }
                            className="hidden h-fit lg:block"
                        >
                            <nav aria-label="Tables" className="space-y-2">
                                <Label
                                    htmlFor="table-filter"
                                    className="sr-only"
                                >
                                    Find a table
                                </Label>
                                <Input
                                    id="table-filter"
                                    value={filter}
                                    onChange={(e) => setFilter(e.target.value)}
                                    placeholder="Find a table"
                                    className="h-9 text-sm"
                                />
                                <ul className="-mx-2 max-h-[65vh] space-y-0.5 overflow-y-auto px-0.5">
                                    {visible.map((t) => (
                                        <li key={t.name}>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setSelected(t.name)
                                                }
                                                aria-current={
                                                    selected === t.name
                                                        ? 'true'
                                                        : undefined
                                                }
                                                className={cn(
                                                    'flex w-full items-baseline justify-between gap-2 rounded-[9px] px-2.5 py-2 text-left text-sm transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                                    selected === t.name
                                                        ? 'bg-lime-soft font-semibold text-lime-text'
                                                        : 'hover:bg-wash',
                                                )}
                                                title={`${formatRows(t.rows)} rows, ${formatBytes(t.bytes)}`}
                                            >
                                                <span className="truncate font-mono text-xs">
                                                    {t.name}
                                                </span>
                                                <span className="shrink-0 text-xs text-muted-foreground tabular-nums">
                                                    {formatRows(t.rows)}
                                                </span>
                                            </button>
                                        </li>
                                    ))}
                                    {visible.length === 0 && (
                                        <li className="px-2.5 py-2 text-sm text-muted-foreground">
                                            No table matches.
                                        </li>
                                    )}
                                </ul>
                                <p className="pt-1 text-[12px] text-muted-foreground">
                                    Row counts are the database&apos;s own
                                    estimates.
                                </p>
                            </nav>
                        </Panel>

                        {selected && (
                            <TableRows
                                key={`${selected}-${reload}`}
                                database={database}
                                table={selected}
                                info={tables.find((t) => t.name === selected)}
                                pageSize={pageSize}
                            />
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

/** A key figure in a sunken tile. */
function Fact({
    label,
    children,
}: Readonly<{ label: string; children: ReactNode }>) {
    return (
        <div className="min-w-0 rounded-[14px] bg-secondary p-3.5 shadow-[inset_0_0_0_1px_var(--border)]">
            <dt className="text-[12px] text-muted-foreground">{label}</dt>
            <dd className="mt-1 truncate text-[17px] font-semibold tracking-[-0.01em]">
                {children}
            </dd>
        </div>
    );
}

DatabaseShow.layout = {
    breadcrumbs: [{ title: 'Databases', href: index() }],
};

function TableRows({
    database,
    table,
    info,
    pageSize,
}: Readonly<{
    database: DatabaseInfo;
    table: string;
    info: TableInfo | undefined;
    pageSize: number;
}>) {
    const [page, setPage] = useState(1);
    const [data, setData] = useState<RowsPage | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError(null);

        getJson<RowsPage>(
            rowsRoute([database.id, table], { query: { page } }).url,
            controller.signal,
        )
            .then(setData)
            .catch((e: Error) => {
                if (e.name !== 'AbortError') {
                    setError(e.message);
                }
            })
            .finally(() => setLoading(false));

        return () => controller.abort();
    }, [database.id, table, page]);

    const first = (page - 1) * pageSize + 1;

    return (
        <Panel
            flush
            aria-label={`Rows of ${table}`}
            className="min-w-0"
            title={<span className="truncate font-mono">{table}</span>}
            description={
                <>
                    {info && (
                        <>
                            {formatRows(info.rows)} rows,{' '}
                            {formatBytes(info.bytes)}
                        </>
                    )}
                    {data &&
                        (data.ordered_by
                            ? ` · newest first, by ${data.ordered_by}`
                            : ' · in storage order (no primary key)')}
                </>
            }
            action={
                <>
                    {loading && <Spinner />}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => setPage((p) => p - 1)}
                        disabled={loading || page === 1}
                    >
                        <ChevronLeft aria-hidden />
                        Newer
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() => setPage((p) => p + 1)}
                        disabled={loading || !data?.has_more}
                    >
                        Older
                        <ChevronRight aria-hidden />
                    </Button>
                </>
            }
        >
            {error ? (
                <p className="px-5 pb-5 text-sm text-err">{error}</p>
            ) : data === null ? (
                <p className="flex items-center gap-2 px-5 pb-5 text-sm text-muted-foreground">
                    <Spinner /> Reading rows…
                </p>
            ) : (
                <>
                    <DataGrid
                        columns={data.columns}
                        rows={data.rows}
                        dimmed={loading}
                        empty={
                            page === 1
                                ? 'This table has no rows.'
                                : 'No more rows.'
                        }
                    />
                    {data.rows.length > 0 && (
                        <p className="flex min-h-12 items-center border-t px-5 py-2 text-[12.5px] text-muted-foreground tabular-nums">
                            Rows {first.toLocaleString()}–
                            {(first + data.rows.length - 1).toLocaleString()}.
                            Long values are cut; hover a cell to see more of it.
                        </p>
                    )}
                </>
            )}
        </Panel>
    );
}

/* Shared grid -------------------------------------------------------------- */

function DataGrid({
    columns,
    rows,
    dimmed = false,
    empty,
}: Readonly<{
    columns: { name: string; type?: string; primary?: boolean }[];
    rows: (string | null)[][];
    dimmed?: boolean;
    empty: string;
}>) {
    return (
        <div
            className={cn(
                'data-table-wrap max-h-[65vh] overflow-y-auto transition-opacity',
                dimmed && 'opacity-60',
            )}
        >
            {columns.length > 0 && (
                <table className="data-table w-max min-w-full [&_td]:h-10 [&_td]:py-1.5">
                    <thead className="sticky top-0 z-10 bg-card">
                        <tr>
                            {columns.map((column, i) => (
                                <th
                                    key={`${column.name}-${i}`}
                                    scope="col"
                                    className="h-auto! py-2! align-bottom"
                                >
                                    <span className="font-mono normal-case">
                                        {column.name}
                                        {column.primary && (
                                            <KeyRound
                                                className="ml-1 inline size-3 text-warn"
                                                aria-label="Primary key"
                                            />
                                        )}
                                    </span>
                                    {column.type && (
                                        <span className="block font-mono font-normal tracking-normal normal-case">
                                            {column.type}
                                        </span>
                                    )}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row, i) => (
                            <tr key={i}>
                                {row.map((cell, j) => (
                                    <td
                                        key={j}
                                        className="max-w-80 truncate align-top font-mono text-xs"
                                        title={cell ?? 'NULL'}
                                    >
                                        {cell === null ? (
                                            <span className="text-muted-foreground/70 italic">
                                                NULL
                                            </span>
                                        ) : cell === '' ? (
                                            <span className="text-muted-foreground/70 italic">
                                                empty
                                            </span>
                                        ) : (
                                            cell
                                        )}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            {rows.length === 0 && (
                <p className="border-t px-5 py-8 text-center text-sm text-muted-foreground">
                    {empty}
                </p>
            )}
        </div>
    );
}

/* SQL ---------------------------------------------------------------------- */

type QueryResult = {
    columns: string[];
    rows: (string | null)[][];
    truncated: boolean;
    milliseconds: number;
};

const exampleQueries: Record<string, string[]> = {
    mysql: [
        'SHOW TABLES',
        'SELECT * FROM users ORDER BY id DESC LIMIT 20',
        'SELECT table_name, table_rows FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_rows DESC',
    ],
    postgresql: [
        "SELECT tablename FROM pg_tables WHERE schemaname = 'public'",
        'SELECT * FROM users ORDER BY id DESC LIMIT 20',
        'SELECT relname, n_live_tup FROM pg_stat_user_tables ORDER BY n_live_tup DESC',
    ],
};

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function SqlQuery({ database }: Readonly<{ database: DatabaseInfo }>) {
    const [sql, setSql] = useState('');
    const [ran, setRan] = useState('');
    const [result, setResult] = useState<QueryResult | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [running, setRunning] = useState(false);

    async function run() {
        const text = sql.trim();

        if (text === '' || running) {
            return;
        }

        setRunning(true);
        setError(null);

        try {
            const response = await fetch(queryRoute(database.id).url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ sql: text }),
            });
            const body = await response.json();

            if (!response.ok) {
                throw new Error(body.message ?? 'The query failed.');
            }

            setResult(body);
            setRan(text);
        } catch (e) {
            setResult(null);
            setError((e as Error).message);
        } finally {
            setRunning(false);
        }
    }

    return (
        <div className="flex flex-col gap-4">
            <Panel
                title={<Label htmlFor="sql">SQL</Label>}
                description={
                    <>
                        Runs as a database account that can only read{' '}
                        <code className="font-mono text-xs">
                            {database.name}
                        </code>
                        , so queries that change data are refused. Shows the
                        result of the last statement, up to 500 rows. Stops
                        after 30 seconds.
                    </>
                }
            >
                <div className="space-y-3">
                    <Textarea
                        id="sql"
                        value={sql}
                        onChange={(e) => setSql(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) {
                                e.preventDefault();
                                void run();
                            }
                        }}
                        placeholder={exampleQueries[database.engine]?.[1]}
                        className="min-h-32 font-mono text-xs"
                        spellCheck={false}
                    />
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex min-w-0 flex-wrap gap-1.5">
                            {(exampleQueries[database.engine] ?? []).map(
                                (example) => (
                                    <button
                                        key={example}
                                        type="button"
                                        onClick={() => setSql(example)}
                                        className="h-7 max-w-full truncate rounded-[8px] px-2.5 font-mono text-xs text-muted-foreground shadow-[inset_0_0_0_1px_var(--input)] transition-colors hover:bg-wash hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                    >
                                        {example}
                                    </button>
                                ),
                            )}
                        </div>
                        <Button
                            type="button"
                            onClick={() => void run()}
                            disabled={running || sql.trim() === ''}
                        >
                            {running ? <Spinner /> : <Play aria-hidden />}
                            Run
                            <kbd className="ml-1 hidden text-xs opacity-70 sm:inline">
                                ⌘↵
                            </kbd>
                        </Button>
                    </div>
                </div>
            </Panel>

            {error && (
                <pre className="overflow-x-auto rounded-[14px] bg-err-tint p-3.5 font-mono text-xs whitespace-pre-wrap text-err">
                    {error}
                </pre>
            )}

            {result && !error && (
                <Panel
                    flush
                    aria-label="Query result"
                    title="Result"
                    description={
                        <span className="tabular-nums">
                            {result.rows.length.toLocaleString()}{' '}
                            {result.rows.length === 1 ? 'row' : 'rows'} in{' '}
                            {result.milliseconds} ms
                            {result.truncated &&
                                ' · only the first 500 are shown; add a LIMIT or a WHERE to narrow it down'}
                            {sql.trim() !== ran &&
                                ' · the SQL has changed since this ran'}
                        </span>
                    }
                >
                    <DataGrid
                        columns={result.columns.map((name) => ({ name }))}
                        rows={result.rows}
                        dimmed={running}
                        empty="The query returned no rows."
                    />
                </Panel>
            )}
        </div>
    );
}

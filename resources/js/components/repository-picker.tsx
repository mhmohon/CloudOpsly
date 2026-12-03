import { Link } from '@inertiajs/react';
import {
    ArrowRight,
    Check,
    ChevronDown,
    Clock,
    FolderGit2,
    Globe,
    Lock,
    Rocket,
    Search,
    Settings2,
    Users,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { repositories, show as githubSettings } from '@/routes/github';

export type Repo = {
    full_name: string;
    private: boolean;
    default_branch: string;
    pushed_at: string | null;
    language: string | null;
    description: string | null;
    installation_id: number;
    account: string;
};

export type Installation = {
    id: number;
    account_login: string;
    account_type: string;
    avatar_url: string | null;
};

type Mode = 'accounts' | 'public';

/** GitHub's colours for common languages, so rows read like the repository page. */
const LANGUAGE_COLORS: Record<string, string> = {
    PHP: '#4F5D95',
    Blade: '#f7523f',
    JavaScript: '#f1e05a',
    TypeScript: '#3178c6',
    Vue: '#41b883',
    Svelte: '#ff3e00',
    Astro: '#ff5a03',
    HTML: '#e34c26',
    CSS: '#663399',
    Python: '#3572A5',
    Go: '#00ADD8',
    Ruby: '#701516',
    Shell: '#89e051',
};

const WORKS_WITH = [
    'Laravel',
    'PHP',
    'WordPress themes & plugins',
    'Node.js',
    'Next.js',
    'Nuxt',
    'React',
    'Vue',
    'Svelte',
    'Astro',
    'Static HTML',
];

/** "https://github.com/acme/shop.git", "github.com/acme/shop" or "acme/shop" become "acme/shop". */
export function parseRepository(input: string): string | null {
    const cleaned = input
        .trim()
        .replace(/^(https?:\/\/)?(www\.)?github\.com\//i, '')
        .replace(/^git@github\.com:/i, '')
        .replace(/\.git$/, '')
        .replace(/\/+$/, '');
    const match = /^([\w.-]+)\/([\w.-]+)/.exec(cleaned);

    return match ? `${match[1]}/${match[2]}` : null;
}

export function RepositoryPicker({
    configured,
    installations,
    selected,
    inspecting,
    onChoose,
    onChange,
}: Readonly<{
    configured: boolean;
    installations: Installation[];
    /** The chosen repository, once it has been read. */
    selected: { full_name: string; private: boolean; branch: string } | null;
    /** The repository being read right now. */
    inspecting: string | null;
    onChoose: (repository: string, installationId: number | null) => void;
    onChange: () => void;
}>) {
    const [mode, setMode] = useState<Mode>(
        configured && installations.length > 0 ? 'accounts' : 'public',
    );
    const [account, setAccount] = useState<number | null>(null);
    const [query, setQuery] = useState('');
    const [repos, setRepos] = useState<Repo[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const searchRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (mode !== 'accounts' || repos !== null) {
            return;
        }

        fetch(repositories().url, { headers: { Accept: 'application/json' } })
            .then(async (response) => {
                const body = await response.json();

                if (!response.ok) {
                    throw new Error(
                        body.message ?? 'Could not load repositories.',
                    );
                }

                setRepos(body.repositories);
            })
            .catch((e: Error) => setError(e.message));
    }, [mode, repos]);

    const pasted = parseRepository(query);
    const looksPasted = pasted !== null && /[/:]/.test(query);
    const current = installations.find((i) => i.id === account) ?? null;

    const visible = useMemo(() => {
        const needle = (looksPasted ? (pasted ?? '') : query)
            .trim()
            .toLowerCase();

        return (repos ?? []).filter(
            (repo) =>
                (account === null || repo.installation_id === account) &&
                repo.full_name.toLowerCase().includes(needle),
        );
    }, [repos, account, query, pasted, looksPasted]);

    // A pasted repository the GitHub App cannot see is tried as a public one.
    const pastedOutsideList =
        looksPasted &&
        pasted !== null &&
        !visible.some(
            (r) => r.full_name.toLowerCase() === pasted.toLowerCase(),
        );

    function usePasted() {
        if (pasted !== null && inspecting === null) {
            onChoose(pasted, null);
        }
    }

    /** Pasting a repository URL reads it right away, using the GitHub App when it can see the repository. */
    function readPasted(text: string) {
        const repository = parseRepository(text);

        if (repository === null || !/[/:]/.test(text) || inspecting !== null) {
            return;
        }

        const known = (repos ?? []).find(
            (r) => r.full_name.toLowerCase() === repository.toLowerCase(),
        );
        onChoose(
            known?.full_name ?? repository,
            known?.installation_id ?? null,
        );
    }

    // Browsers can restore text into the box (back button, autofill) without telling React.
    useEffect(() => {
        const restored = searchRef.current?.value ?? '';

        if (restored !== '') {
            setQuery(restored);
        }
    }, []);

    function switchMode(next: Mode, accountId: number | null = null) {
        setMode(next);
        setAccount(accountId);
        setError(null);
        searchRef.current?.focus();
    }

    if (selected) {
        const [owner, name] = selected.full_name.split('/');

        return (
            <div className="flex items-center gap-3 rounded-xl border bg-card p-3 shadow-card">
                <RepoIcon />
                <div className="min-w-0 flex-1">
                    <p className="truncate text-sm">
                        <span className="text-muted-foreground">{owner}/</span>
                        <span className="font-medium">{name}</span>
                    </p>
                    <p className="flex items-center gap-3 text-xs text-muted-foreground">
                        <Visibility isPrivate={selected.private} />
                        <span className="font-mono">{selected.branch}</span>
                    </p>
                </div>
                <Check
                    className="size-4 text-emerald-600 dark:text-emerald-400"
                    aria-hidden
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onChange}
                >
                    Change
                </Button>
            </div>
        );
    }

    return (
        <section className="overflow-hidden rounded-xl border bg-card shadow-card">
            <header className="flex items-start gap-3 border-b bg-muted/30 p-4">
                <span className="grid size-10 shrink-0 place-items-center rounded-lg border bg-background">
                    <Rocket className="size-5" aria-hidden />
                </span>
                <div>
                    <h2 className="font-medium">Deploy any app from Git</h2>
                    <p className="text-sm text-muted-foreground">
                        Pick a repository. The panel works out how to run it and
                        sets up the rest, from the database to SSL.
                    </p>
                </div>
            </header>

            <div className="space-y-4 p-4">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <label
                        htmlFor="repository_search"
                        className="text-sm font-medium"
                    >
                        What would you like to deploy?
                    </label>
                    <div className="inline-flex items-center gap-0.5 rounded-lg border p-0.5 text-sm">
                        <button
                            type="button"
                            onClick={() => switchMode('public')}
                            aria-pressed={mode === 'public'}
                            className={cn(
                                'flex items-center gap-1.5 rounded-md px-2.5 py-1 transition-colors',
                                mode === 'public'
                                    ? 'bg-muted font-medium'
                                    : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <Globe className="size-4" aria-hidden />
                            Public repository
                        </button>
                        {configured && installations.length > 0 ? (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <button
                                        type="button"
                                        aria-pressed={mode === 'accounts'}
                                        className={cn(
                                            'flex items-center gap-1.5 rounded-md px-2.5 py-1 transition-colors',
                                            mode === 'accounts'
                                                ? 'bg-muted font-medium'
                                                : 'text-muted-foreground hover:text-foreground',
                                        )}
                                    >
                                        <AccountAvatar installation={current} />
                                        {current?.account_login ??
                                            'All accounts'}
                                        <ChevronDown
                                            className="size-3.5"
                                            aria-hidden
                                        />
                                    </button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem
                                        onSelect={() =>
                                            switchMode('accounts', null)
                                        }
                                    >
                                        <AccountAvatar installation={null} />
                                        All accounts
                                    </DropdownMenuItem>
                                    {installations.map((installation) => (
                                        <DropdownMenuItem
                                            key={installation.id}
                                            onSelect={() =>
                                                switchMode(
                                                    'accounts',
                                                    installation.id,
                                                )
                                            }
                                        >
                                            <AccountAvatar
                                                installation={installation}
                                            />
                                            {installation.account_login}
                                        </DropdownMenuItem>
                                    ))}
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem asChild>
                                        <Link href={githubSettings()}>
                                            <Settings2 aria-hidden />
                                            Connect another account
                                        </Link>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        ) : (
                            <Link
                                href={githubSettings()}
                                className="flex items-center gap-1.5 rounded-md px-2.5 py-1 text-muted-foreground transition-colors hover:text-foreground"
                            >
                                <FolderGit2 className="size-4" aria-hidden />
                                Connect GitHub
                            </Link>
                        )}
                    </div>
                </div>

                <div className="relative">
                    <Search
                        className="absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden
                    />
                    <input
                        ref={searchRef}
                        id="repository_search"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        onPaste={(e) =>
                            readPasted(e.clipboardData.getData('text'))
                        }
                        onKeyDown={(e) => {
                            if (e.key !== 'Enter') {
                                return;
                            }

                            e.preventDefault();

                            if (mode === 'public' || pastedOutsideList) {
                                usePasted();
                            } else if (visible.length === 1) {
                                onChoose(
                                    visible[0].full_name,
                                    visible[0].installation_id,
                                );
                            }
                        }}
                        placeholder={
                            mode === 'public'
                                ? 'Paste a URL, such as github.com/owner/repo'
                                : 'Search or paste a repository URL'
                        }
                        autoComplete="off"
                        spellCheck={false}
                        autoFocus
                        className="h-12 w-full rounded-lg border bg-background pr-10 pl-10 text-sm shadow-xs transition-colors outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    />
                    {(inspecting !== null ||
                        (mode === 'accounts' && repos === null && !error)) && (
                        <Spinner className="absolute top-1/2 right-3.5 -translate-y-1/2 text-muted-foreground" />
                    )}
                </div>

                {error && (
                    <p className="text-sm text-destructive" role="alert">
                        {error}
                    </p>
                )}

                {mode === 'public' ? (
                    <PublicHint
                        pasted={query.trim() === '' ? null : pasted}
                        inspecting={inspecting}
                        onUse={usePasted}
                    />
                ) : (
                    <div className="space-y-2">
                        {pastedOutsideList && (
                            <PastedRow
                                repository={pasted}
                                inspecting={inspecting === pasted}
                                onUse={usePasted}
                            />
                        )}

                        {repos === null && !error ? (
                            <>
                                <p className="flex items-center gap-2 text-xs text-muted-foreground">
                                    <Spinner className="size-3" />
                                    Searching repositories…
                                </p>
                                {[0, 1, 2, 3].map((i) => (
                                    <Skeleton
                                        key={i}
                                        className="h-[60px] rounded-lg"
                                        style={{ opacity: 1 - i * 0.2 }}
                                    />
                                ))}
                            </>
                        ) : (
                            repos !== null && (
                                <>
                                    <p className="text-xs text-muted-foreground">
                                        {current
                                            ? `${current.account_login}'s repositories`
                                            : 'Your repositories'}{' '}
                                        · recently pushed first
                                        {query &&
                                            !pastedOutsideList &&
                                            ` · ${visible.length} found`}
                                    </p>
                                    {visible.length === 0 &&
                                    !pastedOutsideList ? (
                                        <p className="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">
                                            No repositories match.{' '}
                                            <Link
                                                href={githubSettings()}
                                                className="underline"
                                            >
                                                Give the GitHub App access to
                                                more
                                            </Link>{' '}
                                            or paste a public URL.
                                        </p>
                                    ) : (
                                        <ul className="-mr-2 max-h-[22rem] space-y-2 overflow-y-auto pr-2">
                                            {visible
                                                .slice(0, 100)
                                                .map((repo) => (
                                                    <li key={repo.full_name}>
                                                        <RepoRow
                                                            repo={repo}
                                                            inspecting={
                                                                inspecting ===
                                                                repo.full_name
                                                            }
                                                            disabled={
                                                                inspecting !==
                                                                null
                                                            }
                                                            onChoose={() =>
                                                                onChoose(
                                                                    repo.full_name,
                                                                    repo.installation_id,
                                                                )
                                                            }
                                                        />
                                                    </li>
                                                ))}
                                        </ul>
                                    )}
                                </>
                            )
                        )}
                    </div>
                )}

                <div className="space-y-2 border-t pt-4">
                    <p className="text-xs text-muted-foreground">Works with</p>
                    <ul className="flex flex-wrap gap-1.5">
                        {WORKS_WITH.map((name) => (
                            <li
                                key={name}
                                className="rounded-md border px-2 py-0.5 text-xs text-muted-foreground"
                            >
                                {name}
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </section>
    );
}

function RepoRow({
    repo,
    inspecting,
    disabled,
    onChoose,
}: Readonly<{
    repo: Repo;
    inspecting: boolean;
    disabled: boolean;
    onChoose: () => void;
}>) {
    const [owner, name] = repo.full_name.split('/');

    return (
        <button
            type="button"
            onClick={onChoose}
            disabled={disabled}
            className={cn(
                'group flex w-full items-center gap-3 rounded-lg border p-2.5 text-left transition-colors hover:border-foreground/20 hover:bg-muted/40 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:cursor-default',
                inspecting && 'border-primary/40 bg-primary/5',
                disabled && !inspecting && 'opacity-60',
            )}
        >
            <RepoIcon />
            <span className="min-w-0 flex-1">
                <span className="block truncate text-sm">
                    <span className="text-muted-foreground">{owner}/</span>
                    <span className="font-medium">{name}</span>
                </span>
                <span className="flex min-w-0 items-center gap-1.5 text-xs text-muted-foreground">
                    {repo.language && (
                        <>
                            <span
                                className="size-2 shrink-0 rounded-full"
                                style={{
                                    backgroundColor:
                                        LANGUAGE_COLORS[repo.language] ??
                                        'var(--muted-foreground)',
                                }}
                                aria-hidden
                            />
                            <span className="shrink-0">{repo.language}</span>
                        </>
                    )}
                    {repo.description && (
                        <span className="truncate">
                            {repo.language && '· '}
                            {repo.description}
                        </span>
                    )}
                </span>
            </span>
            <span className="hidden shrink-0 items-center gap-3 text-xs text-muted-foreground sm:flex">
                <Visibility isPrivate={repo.private} pill />
                <span className="flex min-w-24 items-center gap-1 whitespace-nowrap">
                    <Clock className="size-3.5" aria-hidden />
                    {timeAgo(repo.pushed_at)}
                </span>
            </span>
            {inspecting ? (
                <Spinner className="shrink-0" />
            ) : (
                <ArrowRight
                    className="size-4 shrink-0 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100"
                    aria-hidden
                />
            )}
        </button>
    );
}

function PastedRow({
    repository,
    inspecting,
    onUse,
}: Readonly<{ repository: string; inspecting: boolean; onUse: () => void }>) {
    return (
        <button
            type="button"
            onClick={onUse}
            className="flex w-full items-center gap-3 rounded-lg border border-dashed p-2.5 text-left text-sm transition-colors hover:bg-muted/40"
        >
            <RepoIcon />
            <span className="min-w-0 flex-1">
                <span className="block truncate font-medium">
                    Use {repository}
                </span>
                <span className="text-xs text-muted-foreground">
                    Not in your list, so it is read as a public repository.
                </span>
            </span>
            {inspecting ? (
                <Spinner />
            ) : (
                <ArrowRight className="size-4" aria-hidden />
            )}
        </button>
    );
}

function PublicHint({
    pasted,
    inspecting,
    onUse,
}: Readonly<{
    pasted: string | null;
    inspecting: string | null;
    onUse: () => void;
}>) {
    if (pasted) {
        return (
            <PastedRow
                repository={pasted}
                inspecting={inspecting === pasted}
                onUse={onUse}
            />
        );
    }

    return (
        <p className="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">
            Any public GitHub repository works without connecting an account.
            Pushes are not deployed automatically for these; use Deploy on the
            site page.
        </p>
    );
}

function RepoIcon() {
    return (
        <span className="grid size-9 shrink-0 place-items-center rounded-md border bg-muted/50">
            <FolderGit2 className="size-4 text-muted-foreground" aria-hidden />
        </span>
    );
}

function Visibility({
    isPrivate,
    pill = false,
}: Readonly<{ isPrivate: boolean; pill?: boolean }>) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1',
                pill && 'rounded-full border px-2 py-0.5',
            )}
        >
            {isPrivate ? (
                <Lock className="size-3" aria-hidden />
            ) : (
                <Globe className="size-3" aria-hidden />
            )}
            {isPrivate ? 'Private' : 'Public'}
        </span>
    );
}

function AccountAvatar({
    installation,
}: Readonly<{ installation: Installation | null }>) {
    if (installation?.avatar_url) {
        return (
            <img
                src={installation.avatar_url}
                alt=""
                className="size-5 rounded-full"
            />
        );
    }

    if (!installation) {
        return <Users className="size-4" aria-hidden />;
    }

    return (
        <span className="grid size-5 place-items-center rounded-full bg-muted text-[10px] font-medium uppercase">
            {installation.account_login[0]}
        </span>
    );
}

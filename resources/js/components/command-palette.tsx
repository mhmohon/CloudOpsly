import { router, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { CornerDownLeft, Database, Globe, Search, Server } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { cn, toUrl } from '@/lib/utils';
import { show as showDatabase } from '@/routes/databases';
import { show as showServer } from '@/routes/servers';
import { show as showSite } from '@/routes/sites';
import type { NavGroup } from '@/types';

const OPEN = 'palette:open';

/** Open the search palette from anywhere, such as the sidebar's search field. */
export function openPalette(): void {
    window.dispatchEvent(new Event(OPEN));
}

type Entry = {
    id: string;
    label: string;
    hint?: string;
    section: string;
    icon?: LucideIcon | null;
    href: string;
    external?: boolean;
};

/**
 * ⌘K / Ctrl+K: jump to any page, server, site or database by typing part of its name.
 * Arrow keys move, Enter opens, Esc closes.
 */
export function CommandPalette({
    groups,
    actions,
}: Readonly<{ groups: NavGroup[]; actions: Entry[] }>) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [at, setAt] = useState(0);
    const { palette } = usePage().props;
    const list = useRef<HTMLUListElement>(null);

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (
                event.key.toLowerCase() === 'k' &&
                (event.metaKey || event.ctrlKey)
            ) {
                event.preventDefault();
                setOpen((was) => !was);
            }
        };
        const onOpen = () => setOpen(true);

        window.addEventListener('keydown', onKey);
        window.addEventListener(OPEN, onOpen);

        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener(OPEN, onOpen);
        };
    }, []);

    // The servers, sites and databases load the first time the palette opens.
    useEffect(() => {
        if (open && !palette) {
            router.reload({ only: ['palette'] });
        }
    }, [open, palette]);

    const entries = useMemo<Entry[]>(() => {
        const pages = groups.flatMap((group) =>
            group.items.map((item) => ({
                id: `page:${item.title}`,
                label: item.title,
                section: 'Pages',
                icon: item.icon,
                href: toUrl(item.href),
                external: item.external,
            })),
        );
        const things: Entry[] = [
            ...(palette?.servers ?? []).map((s) => ({
                id: `server:${s.id}`,
                label: s.name,
                hint: s.ip_address,
                section: 'Servers',
                icon: Server,
                href: toUrl(showServer(s.id)),
            })),
            ...(palette?.sites ?? []).map((s) => ({
                id: `site:${s.id}`,
                label: s.domain,
                section: 'Sites',
                icon: Globe,
                href: toUrl(showSite(s.id)),
            })),
            ...(palette?.databases ?? []).map((d) => ({
                id: `database:${d.id}`,
                label: d.name,
                section: 'Databases',
                icon: Database,
                href: toUrl(showDatabase(d.id)),
            })),
        ];

        return [...actions, ...pages, ...things];
    }, [groups, actions, palette]);

    const q = query.trim().toLowerCase();
    const results = (
        q === ''
            ? entries.filter(
                  (e) =>
                      e.section !== 'Servers' &&
                      e.section !== 'Sites' &&
                      e.section !== 'Databases',
              )
            : entries.filter((e) =>
                  `${e.label} ${e.hint ?? ''}`.toLowerCase().includes(q),
              )
    ).slice(0, 40);

    useEffect(() => setAt(0), [query, open]);

    useEffect(() => {
        list.current
            ?.querySelector(`[data-index="${at}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [at]);

    const go = (entry: Entry | undefined) => {
        if (!entry) {
            return;
        }

        setOpen(false);
        setQuery('');

        if (entry.external) {
            window.location.href = entry.href;
        } else {
            router.visit(entry.href);
        }
    };

    let lastSection = '';

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent className="top-[16vh] translate-y-0 gap-0 overflow-hidden p-0 sm:max-w-[560px] [&>button:last-child]:hidden">
                <DialogTitle className="sr-only">Search the panel</DialogTitle>
                <DialogDescription className="sr-only">
                    Type to find a page, server, site or database. Use the arrow
                    keys to move and Enter to open.
                </DialogDescription>
                <div className="flex h-14 items-center gap-3 border-b px-4">
                    <Search
                        className="size-[18px] text-muted-foreground"
                        aria-hidden
                    />
                    <input
                        autoFocus
                        role="combobox"
                        aria-expanded
                        aria-controls="palette-results"
                        aria-activedescendant={
                            results[at]
                                ? `palette-${results[at].id}`
                                : undefined
                        }
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'ArrowDown') {
                                event.preventDefault();
                                setAt((i) =>
                                    Math.min(i + 1, results.length - 1),
                                );
                            } else if (event.key === 'ArrowUp') {
                                event.preventDefault();
                                setAt((i) => Math.max(i - 1, 0));
                            } else if (event.key === 'Enter') {
                                event.preventDefault();
                                go(results[at]);
                            }
                        }}
                        placeholder="Search pages, servers, sites, databases…"
                        className="h-full flex-1 bg-transparent text-[15px] outline-none placeholder:text-muted-foreground"
                    />
                    <kbd className="grid h-6 place-items-center rounded-[7px] bg-wash px-1.5 text-[11px] font-semibold text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]">
                        Esc
                    </kbd>
                </div>
                <ul
                    ref={list}
                    id="palette-results"
                    role="listbox"
                    aria-label="Results"
                    className="max-h-[min(420px,60vh)] overflow-y-auto p-2"
                >
                    {results.length === 0 && (
                        <li className="px-3 py-10 text-center text-sm text-muted-foreground">
                            Nothing matches “{query}”.
                        </li>
                    )}
                    {results.map((entry, i) => {
                        const heading =
                            entry.section !== lastSection
                                ? entry.section
                                : null;
                        lastSection = entry.section;

                        return (
                            <li key={entry.id} role="presentation">
                                {heading && (
                                    <p
                                        role="presentation"
                                        className="px-3 pt-2.5 pb-1 text-[11px] font-bold tracking-[0.08em] text-muted-foreground uppercase"
                                    >
                                        {heading}
                                    </p>
                                )}
                                <div
                                    id={`palette-${entry.id}`}
                                    role="option"
                                    aria-selected={i === at}
                                    data-index={i}
                                    onMouseMove={() => setAt(i)}
                                    onClick={() => go(entry)}
                                    className={cn(
                                        'flex h-10 cursor-pointer items-center gap-3 rounded-[10px] px-3 text-[13.5px] font-semibold',
                                        i === at
                                            ? 'bg-lime-soft text-lime-text'
                                            : 'text-secondary-foreground',
                                    )}
                                >
                                    {entry.icon && (
                                        <entry.icon
                                            className="size-4 shrink-0"
                                            aria-hidden
                                        />
                                    )}
                                    <span className="truncate">
                                        {entry.label}
                                    </span>
                                    {entry.hint && (
                                        <span className="truncate font-mono text-[12px] font-medium text-muted-foreground">
                                            {entry.hint}
                                        </span>
                                    )}
                                    {i === at && (
                                        <CornerDownLeft
                                            className="ml-auto size-3.5 shrink-0"
                                            aria-hidden
                                        />
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            </DialogContent>
        </Dialog>
    );
}

export type { Entry as PaletteEntry };

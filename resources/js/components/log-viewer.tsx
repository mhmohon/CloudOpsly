import {
    AlertTriangle,
    Check,
    ChevronRight,
    Circle,
    Copy,
    Download,
    LoaderCircle,
    Search,
    WrapText,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Segmented } from '@/components/kit/segmented';
import { Button } from '@/components/ui/button';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';
import type { StepStatus, TaskDetail } from '@/types';
import { isFinished } from '@/types/tasks';

type Line = { n: number; text: string };

type Section = {
    name: string;
    status: StepStatus;
    lines: Line[];
};

const stepLook: Record<
    StepStatus,
    { icon: typeof Check; className: string; label: string }
> = {
    pending: {
        icon: Circle,
        className: 'text-zinc-500 bg-zinc-800/60',
        label: 'Not started',
    },
    running: {
        icon: LoaderCircle,
        className: 'text-sky-300 bg-sky-400/15 [&>svg]:animate-spin',
        label: 'In progress',
    },
    done: {
        icon: Check,
        className: 'text-emerald-300 bg-emerald-400/15',
        label: 'Done',
    },
    warning: {
        icon: AlertTriangle,
        className: 'text-amber-300 bg-amber-400/15',
        label: 'Finished with a warning',
    },
    failed: {
        icon: X,
        className: 'text-red-300 bg-red-400/15',
        label: 'Failed',
    },
    skipped: {
        icon: Check,
        className: 'text-zinc-500 bg-zinc-800/60',
        label: 'Done in the last run',
    },
};

/**
 * Split a task's output into one section per `::step::` marker, matched to the task's
 * planned steps. Steps not reached yet are listed too, so the reader sees what is left.
 */
export function parseSections(
    output: string,
    steps: TaskDetail['steps'],
    status: TaskDetail['status'],
): Section[] {
    const sections: Section[] = [];
    let current: Section = { name: 'Preparing', status: 'done', lines: [] };

    output.split('\n').forEach((text, i) => {
        if (text.startsWith('::step:: ')) {
            if (
                current.name !== 'Preparing' ||
                current.lines.some((l) => l.text.trim() !== '')
            ) {
                sections.push(current);
            }

            current = { name: text.slice(9).trim(), status: 'done', lines: [] };

            return;
        }

        current.lines.push({ n: i + 1, text });
    });

    if (
        current.name !== 'Preparing' ||
        current.lines.some((l) => l.text.trim() !== '')
    ) {
        sections.push(current);
    }

    // Drop the empty line a trailing newline leaves.
    const last = sections.at(-1);
    if (last && last.lines.at(-1)?.text === '') {
        last.lines.pop();
    }

    const planned = new Map(steps.map((s) => [s.name, s.status]));
    const finished = isFinished(status);

    sections.forEach((section, i) => {
        const known = planned.get(section.name);
        const isLast = i === sections.length - 1;

        if (known && known !== 'pending') {
            section.status = known;
        } else if (isLast && !finished) {
            section.status = 'running';
        } else if (isLast && status === 'failed') {
            section.status = 'failed';
        } else if (section.lines.some((l) => l.text.startsWith('::warn:: '))) {
            section.status = 'warning';
        }
    });

    const seen = new Set(sections.map((s) => s.name));
    for (const step of steps) {
        if (!seen.has(step.name)) {
            sections.push({
                name: step.name,
                status: step.status === 'skipped' ? 'skipped' : 'pending',
                lines: [],
            });
        }
    }

    return sections;
}

/**
 * A task's log: its steps as sections that open and close, or the whole output, with
 * find, wrap, copy and download. Follows new output while the task runs, unless the
 * reader has scrolled up.
 */
export function LogViewer({
    task,
    fileName = 'task',
    className,
    toolbarStart,
}: Readonly<{
    task: Pick<TaskDetail, 'output' | 'steps' | 'status'>;
    fileName?: string;
    className?: string;
    /** Something to show at the start of the toolbar, before the view switch. */
    toolbarStart?: ReactNode;
}>) {
    const live = !isFinished(task.status);
    const [view, setView] = useState<'steps' | 'raw'>('steps');
    const [wrap, setWrap] = useState(true);
    const [query, setQuery] = useState('');
    const [opened, setOpened] = useState<Record<string, boolean>>({});
    const [matchAt, setMatchAt] = useState(0);
    const [copied, copy] = useClipboard();
    const body = useRef<HTMLDivElement>(null);
    const pinned = useRef(true);

    const sections = useMemo(
        () => parseSections(task.output, task.steps, task.status),
        [task.output, task.steps, task.status],
    );
    const allLines = useMemo(() => {
        const lines = task.output.split('\n');

        if (lines.at(-1) === '') {
            lines.pop();
        }

        return lines.map((text, i) => ({ n: i + 1, text }));
    }, [task.output]);

    const needle = query.trim().toLowerCase();
    const matches = useMemo(
        () =>
            needle === ''
                ? []
                : allLines
                      .filter((l) => l.text.toLowerCase().includes(needle))
                      .map((l) => l.n),
        [allLines, needle],
    );

    const isOpen = (section: Section) => {
        if (needle !== '') {
            return section.lines.some((l) =>
                l.text.toLowerCase().includes(needle),
            );
        }

        return (
            opened[section.name] ??
            (section.status === 'failed' ||
                section.status === 'running' ||
                section.status === 'warning')
        );
    };

    // Follow the newest output while the task runs.
    useLayoutEffect(() => {
        const el = body.current;

        if (el && live && pinned.current) {
            el.scrollTop = el.scrollHeight;
        }
    }, [task.output, live]);

    // Bring the chosen match into view.
    useEffect(() => {
        if (matches.length === 0) {
            return;
        }

        const n = matches[matchAt % matches.length];
        body.current
            ?.querySelector(`[data-line="${n}"]`)
            ?.scrollIntoView({ block: 'center' });
    }, [matchAt, matches, view]);

    const download = () => {
        const blob = new Blob([task.output], { type: 'text/plain' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = `${fileName}.log`;
        link.click();
        URL.revokeObjectURL(url);
    };

    const current =
        matches.length > 0 ? matches[matchAt % matches.length] : null;

    return (
        <div className={cn('flex min-w-0 flex-col gap-3', className)}>
            <div className="flex flex-wrap items-center gap-2">
                {toolbarStart}
                <Segmented
                    label="Log view"
                    size="sm"
                    value={view}
                    onChange={setView}
                    options={[
                        ['steps', 'Build steps'],
                        ['raw', 'Raw output'],
                    ]}
                />
                <span className="text-[12px] text-muted-foreground tabular-nums">
                    {allLines.length.toLocaleString()}{' '}
                    {allLines.length === 1 ? 'line' : 'lines'}
                </span>
                <div className="ml-auto flex flex-wrap items-center gap-2">
                    <label className="relative flex items-center">
                        <span className="sr-only">Find in log</span>
                        <Search
                            aria-hidden
                            className="pointer-events-none absolute left-2.5 size-3.5 text-muted-foreground"
                        />
                        <input
                            type="search"
                            value={query}
                            onChange={(e) => {
                                setQuery(e.target.value);
                                setMatchAt(0);
                            }}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && matches.length > 0) {
                                    e.preventDefault();
                                    setMatchAt((at) =>
                                        e.shiftKey
                                            ? (at - 1 + matches.length) %
                                              matches.length
                                            : (at + 1) % matches.length,
                                    );
                                }

                                if (e.key === 'Escape') {
                                    setQuery('');
                                }
                            }}
                            placeholder="Find in log"
                            className="h-8 w-44 rounded-[9px] bg-secondary pr-14 pl-8 text-[12.5px] shadow-[inset_0_0_0_1px_var(--border)] outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring sm:w-52"
                        />
                        {needle !== '' && (
                            <span
                                aria-live="polite"
                                className="pointer-events-none absolute right-2.5 text-[11px] text-muted-foreground tabular-nums"
                            >
                                {matches.length === 0
                                    ? 'None'
                                    : `${(matchAt % matches.length) + 1}/${matches.length}`}
                            </span>
                        )}
                    </label>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        aria-pressed={wrap}
                        onClick={() => setWrap((w) => !w)}
                        className={cn(wrap && 'bg-wash')}
                    >
                        <WrapText aria-hidden />
                        Wrap
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => copy(task.output)}
                    >
                        {copied ? <Check aria-hidden /> : <Copy aria-hidden />}
                        {copied ? 'Copied' : 'Copy'}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={download}
                        disabled={task.output === ''}
                    >
                        <Download aria-hidden />
                        Download
                    </Button>
                </div>
            </div>

            <div
                ref={body}
                onScroll={(e) => {
                    const el = e.currentTarget;
                    pinned.current =
                        el.scrollHeight - el.scrollTop - el.clientHeight < 40;
                }}
                className="max-h-[68vh] min-h-24 overflow-auto rounded-[14px] bg-zinc-950 font-mono text-[12px] leading-[1.65] text-zinc-200 shadow-[inset_0_0_0_1px_var(--border),inset_0_2px_6px_#0000004d]"
            >
                {view === 'raw' ? (
                    <div className="py-3">
                        {allLines.length === 0 ? (
                            <Waiting live={live} />
                        ) : (
                            allLines.map((line) => (
                                <LogLine
                                    key={line.n}
                                    line={line}
                                    wrap={wrap}
                                    needle={needle}
                                    current={current === line.n}
                                    raw
                                />
                            ))
                        )}
                    </div>
                ) : sections.length === 0 ? (
                    <div className="py-3">
                        <Waiting live={live} />
                    </div>
                ) : (
                    <ul className="divide-y divide-white/[0.06]">
                        {sections.map((section) => {
                            const open = isOpen(section);
                            const look = stepLook[section.status];
                            const Icon = look.icon;
                            const lineCount = section.lines.filter(
                                (l) => !l.text.startsWith('::fact:: '),
                            ).length;

                            return (
                                <li key={section.name}>
                                    <button
                                        type="button"
                                        aria-expanded={open}
                                        disabled={section.lines.length === 0}
                                        onClick={() =>
                                            setOpened((o) => ({
                                                ...o,
                                                [section.name]: !open,
                                            }))
                                        }
                                        className={cn(
                                            'sticky top-0 z-[1] flex w-full items-center gap-3 bg-zinc-950 px-3.5 py-2.5 text-left transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset enabled:cursor-pointer enabled:hover:bg-white/[0.03]',
                                            section.status === 'pending' &&
                                                'text-zinc-500',
                                        )}
                                    >
                                        <ChevronRight
                                            aria-hidden
                                            className={cn(
                                                'size-3.5 shrink-0 text-zinc-500 transition-transform duration-200',
                                                open && 'rotate-90',
                                                section.lines.length === 0 &&
                                                    'opacity-0',
                                            )}
                                        />
                                        <span
                                            className={cn(
                                                'grid size-5 shrink-0 place-items-center rounded-full',
                                                look.className,
                                            )}
                                        >
                                            <Icon
                                                aria-label={look.label}
                                                className="size-3"
                                            />
                                        </span>
                                        <span className="min-w-0 flex-1 truncate font-medium">
                                            {section.name}
                                        </span>
                                        <span className="shrink-0 font-sans text-[11px] text-zinc-500 tabular-nums">
                                            {section.status === 'pending'
                                                ? live
                                                    ? 'Waiting'
                                                    : 'Not run'
                                                : section.status ===
                                                        'skipped' &&
                                                    lineCount === 0
                                                  ? 'Done in the last run'
                                                  : `${lineCount} ${lineCount === 1 ? 'line' : 'lines'}`}
                                        </span>
                                    </button>
                                    {open && section.lines.length > 0 && (
                                        <div className="pb-2.5">
                                            {section.lines.map((line) => (
                                                <LogLine
                                                    key={line.n}
                                                    line={line}
                                                    wrap={wrap}
                                                    needle={needle}
                                                    current={current === line.n}
                                                />
                                            ))}
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
            </div>
        </div>
    );
}

function Waiting({ live }: Readonly<{ live: boolean }>) {
    return (
        <p className="px-4 text-zinc-500">
            {live ? 'Waiting for output…' : 'No output.'}
        </p>
    );
}

function LogLine({
    line,
    wrap,
    needle,
    current,
    raw = false,
}: Readonly<{
    line: Line;
    wrap: boolean;
    needle: string;
    current: boolean;
    raw?: boolean;
}>) {
    let text = line.text;
    let tone = '';

    if (text.startsWith('::step:: ')) {
        text = `▸ ${text.slice(9)}`;
        tone = 'mt-2 font-semibold text-[#b4c9a0]';
    } else if (text.startsWith('::error:: ')) {
        text = `✕ ${text.slice(10)}`;
        tone = 'text-red-400';
    } else if (text.startsWith('::warn:: ')) {
        text = `! ${text.slice(9)}`;
        tone = 'text-amber-300';
    } else if (text.startsWith('::fact:: ')) {
        if (!raw) {
            return null;
        }

        text = text.slice(9);
        tone = 'text-zinc-500';
    }

    return (
        <div
            data-line={line.n}
            className={cn(
                'flex gap-4 px-3.5 hover:bg-white/[0.03]',
                current && 'bg-amber-400/10',
            )}
        >
            <span
                aria-hidden
                className="w-9 shrink-0 text-right text-zinc-600 tabular-nums select-none"
            >
                {line.n}
            </span>
            <span
                className={cn(
                    'min-w-0 flex-1',
                    wrap ? 'break-all whitespace-pre-wrap' : 'whitespace-pre',
                    tone,
                )}
            >
                {text === '' ? ' ' : <Highlight text={text} needle={needle} />}
            </span>
        </div>
    );
}

function Highlight({
    text,
    needle,
}: Readonly<{ text: string; needle: string }>) {
    if (needle === '') {
        return text;
    }

    const parts: ReactNode[] = [];
    const lower = text.toLowerCase();
    let from = 0;
    let at = lower.indexOf(needle);

    while (at !== -1) {
        parts.push(text.slice(from, at));
        parts.push(
            <mark
                key={at}
                className="rounded-[3px] bg-amber-300/80 px-px text-zinc-950"
            >
                {text.slice(at, at + needle.length)}
            </mark>,
        );
        from = at + needle.length;
        at = lower.indexOf(needle, from);
    }

    parts.push(text.slice(from));

    return parts;
}

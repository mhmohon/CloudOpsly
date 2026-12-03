import { AlertTriangle, Check, Circle, LoaderCircle, X } from 'lucide-react';
import { useLayoutEffect, useRef } from 'react';
import { cn } from '@/lib/utils';
import type { StepStatus, TaskDetail } from '@/types';
import { isFinished } from '@/types/tasks';

const stepIcons: Record<
    StepStatus,
    { icon: typeof Check; className: string; label: string }
> = {
    pending: {
        icon: Circle,
        className: 'text-muted-foreground/50',
        label: 'Not started',
    },
    running: {
        icon: LoaderCircle,
        className: 'animate-spin text-blue-600 dark:text-blue-400',
        label: 'In progress',
    },
    done: {
        icon: Check,
        className: 'text-emerald-600 dark:text-emerald-400',
        label: 'Done',
    },
    warning: {
        icon: AlertTriangle,
        className: 'text-amber-600 dark:text-amber-400',
        label: 'Finished with a warning',
    },
    failed: {
        icon: X,
        className: 'text-red-600 dark:text-red-400',
        label: 'Failed',
    },
    // A retry continues from the step that failed. The steps before it are not run again.
    skipped: {
        icon: Check,
        className: 'text-muted-foreground/70',
        label: 'Done in the last run',
    },
};

/**
 * A task's step checklist beside its live output.
 */
export function TaskProgress({ task }: Readonly<{ task: TaskDetail }>) {
    return (
        <div className="grid gap-6 lg:grid-cols-[minmax(14rem,18rem)_1fr]">
            {task.steps.length > 0 && <StepList steps={task.steps} />}
            <TaskOutput
                text={task.output}
                live={!isFinished(task.status)}
                className={cn(task.steps.length === 0 && 'lg:col-span-2')}
            />
        </div>
    );
}

export function StepList({ steps }: Readonly<{ steps: TaskDetail['steps'] }>) {
    const done = steps.filter(
        (step) =>
            step.status === 'done' ||
            step.status === 'warning' ||
            step.status === 'skipped',
    ).length;

    return (
        <section aria-label="Steps" className="h-fit rounded-xl border p-4">
            <h2 className="mb-3 flex items-baseline justify-between text-sm font-medium">
                Steps
                <span className="text-xs font-normal text-muted-foreground tabular-nums">
                    {done} of {steps.length}
                </span>
            </h2>
            <ol className="space-y-2.5">
                {steps.map((step) => {
                    const {
                        icon: Icon,
                        className,
                        label,
                    } = stepIcons[step.status];

                    return (
                        <li
                            key={step.name}
                            className="flex items-start gap-2.5 text-sm"
                        >
                            <Icon
                                className={cn(
                                    'mt-0.5 size-4 shrink-0',
                                    className,
                                )}
                                aria-label={label}
                            />
                            <span
                                className={cn(
                                    (step.status === 'pending' ||
                                        step.status === 'skipped') &&
                                        'text-muted-foreground',
                                )}
                            >
                                {step.name}
                                {step.status === 'skipped' && (
                                    <span className="block text-xs text-muted-foreground">
                                        Done in the last run
                                    </span>
                                )}
                                {step.status === 'warning' && (
                                    <span className="block text-xs text-amber-700 dark:text-amber-400">
                                        Didn&apos;t work; see the output
                                    </span>
                                )}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}

export function TaskOutput({
    text,
    live,
    className,
    pinToBottom = true,
}: Readonly<{
    text: string;
    live: boolean;
    className?: string;
    pinToBottom?: boolean;
}>) {
    const ref = useRef<HTMLPreElement>(null);
    const pinnedToBottom = useRef(pinToBottom);

    // Follow new output, unless the reader has scrolled up to look at something.
    useLayoutEffect(() => {
        const el = ref.current;

        if (el && pinnedToBottom.current) {
            el.scrollTop = el.scrollHeight;
        }
    }, [text]);

    const lines = text.split('\n');

    return (
        <section aria-label="Output" className={cn('min-w-0', className)}>
            <pre
                ref={ref}
                onScroll={(event) => {
                    const el = event.currentTarget;
                    pinnedToBottom.current =
                        pinToBottom &&
                        el.scrollHeight - el.scrollTop - el.clientHeight < 40;
                }}
                className="max-h-[70vh] min-h-64 overflow-auto rounded-xl bg-zinc-950 p-4 font-mono text-xs leading-relaxed text-zinc-200"
            >
                {text === '' ? (
                    <span className="text-zinc-500">
                        {live ? 'Waiting for output…' : 'No output.'}
                    </span>
                ) : (
                    lines.map((line, i) => <OutputLine key={i} line={line} />)
                )}
            </pre>
        </section>
    );
}

function OutputLine({ line }: Readonly<{ line: string }>) {
    if (line.startsWith('::step:: ')) {
        return (
            <div className="mt-3 font-semibold text-sky-300 first:mt-0">
                ▸ {line.slice(9)}
            </div>
        );
    }

    if (line.startsWith('::error:: ')) {
        return <div className="text-red-400">✕ {line.slice(10)}</div>;
    }

    if (line.startsWith('::fact:: ')) {
        return <div className="text-zinc-500">{line.slice(9)}</div>;
    }

    return <div className="break-all whitespace-pre-wrap">{line || ' '}</div>;
}

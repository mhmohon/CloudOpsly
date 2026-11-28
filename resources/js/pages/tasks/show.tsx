import { Form, Head, Link, usePoll } from '@inertiajs/react';
import { Check, Circle, LoaderCircle, RotateCw, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef } from 'react';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { duration, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index, retry, show } from '@/routes/tasks';
import type { StepStatus, TaskDetail } from '@/types';
import { isFinished } from '@/types/tasks';

export default function TaskShow({ task }: Readonly<{ task: TaskDetail }>) {
    const finished = isFinished(task.status);
    const { start, stop } = usePoll(
        2000,
        { only: ['task'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (finished) {
            stop();
        } else {
            start();
        }
    }, [finished, start, stop]);

    return (
        <>
            <Head title={task.name} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="space-y-1.5">
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="text-xl font-semibold tracking-tight">
                                {task.name}
                            </h1>
                            <TaskStatusBadge status={task.status} />
                        </div>
                        <p className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground">
                            <span className="tabular-nums">
                                Task #{task.id}
                            </span>
                            {task.server && (
                                <span>
                                    {task.server.name}{' '}
                                    <span className="font-mono text-xs">
                                        {task.server.ip_address}
                                    </span>
                                </span>
                            )}
                            <span>
                                Started{' '}
                                {timeAgo(task.started_at ?? task.created_at)}
                            </span>
                            <span className="tabular-nums">
                                {finished ? 'Took' : 'Running for'}{' '}
                                {duration(task.started_at, task.finished_at)}
                            </span>
                            {task.started_by && (
                                <span>by {task.started_by}</span>
                            )}
                            {task.retry_of_id && (
                                <Link
                                    href={show(task.retry_of_id)}
                                    className="underline underline-offset-2"
                                >
                                    Retry of #{task.retry_of_id}
                                </Link>
                            )}
                        </p>
                    </div>

                    {task.status === 'failed' && (
                        <Form {...retry.form(task.id)}>
                            {({ processing }) => (
                                <Button type="submit" disabled={processing}>
                                    <RotateCw
                                        className={cn(
                                            processing && 'animate-spin',
                                        )}
                                        aria-hidden
                                    />
                                    Retry
                                </Button>
                            )}
                        </Form>
                    )}
                </header>

                {task.status === 'failed' && task.error && (
                    <Alert variant="destructive">
                        <X aria-hidden />
                        <AlertTitle>This task failed</AlertTitle>
                        <AlertDescription>
                            <p>{task.error}</p>
                            <p>
                                The output below shows where it stopped.
                                Retrying is safe: finished steps are skipped
                                quickly.
                            </p>
                        </AlertDescription>
                    </Alert>
                )}

                {task.status === 'pending' && (
                    <Alert>
                        <LoaderCircle className="animate-spin" aria-hidden />
                        <AlertTitle>Waiting to start</AlertTitle>
                        <AlertDescription>
                            The task is queued. It waits while another task runs
                            on the same server. If it never starts, check that
                            the queue worker is running (
                            <code className="font-mono text-xs">
                                composer run dev
                            </code>{' '}
                            starts one).
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid gap-6 lg:grid-cols-[minmax(14rem,18rem)_1fr]">
                    {task.steps.length > 0 && <StepList steps={task.steps} />}
                    <Output
                        text={task.output}
                        live={!finished}
                        className={cn(
                            task.steps.length === 0 && 'lg:col-span-2',
                        )}
                    />
                </div>
            </div>
        </>
    );
}

TaskShow.layout = {
    breadcrumbs: [{ title: 'Activity', href: index() }],
};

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
    failed: {
        icon: X,
        className: 'text-red-600 dark:text-red-400',
        label: 'Failed',
    },
};

function StepList({ steps }: Readonly<{ steps: TaskDetail['steps'] }>) {
    return (
        <section aria-label="Steps" className="h-fit rounded-xl border p-4">
            <h2 className="mb-3 text-sm font-medium">Steps</h2>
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
                                    step.status === 'pending' &&
                                        'text-muted-foreground',
                                )}
                            >
                                {step.name}
                            </span>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}

function Output({
    text,
    live,
    className,
}: Readonly<{ text: string; live: boolean; className?: string }>) {
    const ref = useRef<HTMLPreElement>(null);
    const pinnedToBottom = useRef(true);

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

    return <div className="break-all whitespace-pre-wrap">{line || ' '}</div>;
}

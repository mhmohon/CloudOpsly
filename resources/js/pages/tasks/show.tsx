import { Form, Head, Link, usePoll } from '@inertiajs/react';
import { LoaderCircle, RotateCw, X } from 'lucide-react';
import { useEffect } from 'react';
import { TaskProgress } from '@/components/task-progress';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { RevealText } from '@/components/reveal-text';
import { duration, timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index, retry, show } from '@/routes/tasks';
import type { TaskDetail } from '@/types';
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
                            <h1 className="text-[26px] leading-tight font-semibold tracking-[-0.025em] md:text-[30px]">
                                <RevealText text={task.name} />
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

                <TaskProgress task={task} />
            </div>
        </>
    );
}

TaskShow.layout = {
    breadcrumbs: [{ title: 'Activity', href: index() }],
};

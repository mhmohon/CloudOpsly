import { Form, Head, Link, usePoll } from '@inertiajs/react';
import { LoaderCircle, RotateCw, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect } from 'react';
import { PageHeader } from '@/components/kit/page-header';
import { TaskProgress } from '@/components/task-progress';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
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
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title={task.name}
                    eyebrow={<TaskStatusBadge status={task.status} />}
                    description={
                        <span className="flex flex-wrap gap-x-4 gap-y-1">
                            <span className="tabular-nums">
                                Task #{task.id}
                            </span>
                            {task.retry_of_id && (
                                <Link
                                    href={show(task.retry_of_id)}
                                    className="font-semibold text-lime-text hover:underline"
                                >
                                    Retry of #{task.retry_of_id}
                                </Link>
                            )}
                        </span>
                    }
                    actions={
                        task.status === 'failed' && (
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
                        )
                    }
                />

                <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Fact label="Server">
                        {task.server ? (
                            <>
                                {task.server.name}
                                <span className="ml-2 font-mono text-[12px] font-normal text-muted-foreground">
                                    {task.server.ip_address}
                                </span>
                            </>
                        ) : (
                            '—'
                        )}
                    </Fact>
                    <Fact label="Started">
                        {timeAgo(task.started_at ?? task.created_at)}
                    </Fact>
                    <Fact label={finished ? 'Took' : 'Running for'}>
                        <span className="tabular-nums">
                            {duration(task.started_at, task.finished_at)}
                        </span>
                    </Fact>
                    <Fact label="Started by">{task.started_by ?? '—'}</Fact>
                </dl>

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

TaskShow.layout = {
    breadcrumbs: [{ title: 'Activity', href: index() }],
};

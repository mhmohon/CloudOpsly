import { Head, Link, usePoll } from '@inertiajs/react';
import { Activity } from 'lucide-react';
import { useEffect } from 'react';
import Heading from '@/components/heading';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Button } from '@/components/ui/button';
import { duration, timeAgo } from '@/lib/format';
import { index, show } from '@/routes/tasks';
import type { Paginated, TaskSummary } from '@/types';
import { isFinished } from '@/types/tasks';

export default function TasksIndex({
    tasks,
}: Readonly<{ tasks: Paginated<TaskSummary> }>) {
    const anyActive = tasks.data.some((task) => !isFinished(task.status));
    const { start, stop } = usePoll(
        3000,
        { only: ['tasks'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (anyActive) {
            start();
        } else {
            stop();
        }
    }, [anyActive, start, stop]);

    return (
        <>
            <Head title="Activity" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <Heading
                    title="Activity"
                    description="Every script the panel has run on your servers, newest first."
                />

                {tasks.data.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 rounded-xl border border-dashed px-6 py-16 text-center">
                        <Activity
                            className="size-8 text-muted-foreground"
                            aria-hidden
                        />
                        <p className="font-medium">Nothing has run yet</p>
                        <p className="max-w-sm text-sm text-muted-foreground">
                            When the panel connects to a server, deploys a site
                            or creates a database, the run and its full output
                            appear here.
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
                                        Task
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
                                        Status
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 font-medium"
                                    >
                                        Started
                                    </th>
                                    <th
                                        scope="col"
                                        className="px-4 py-2.5 text-right font-medium"
                                    >
                                        Duration
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y">
                                {tasks.data.map((task) => (
                                    <tr
                                        key={task.id}
                                        className="hover:bg-muted/30"
                                    >
                                        <td className="px-4 py-3">
                                            <Link
                                                href={show(task.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {task.name}
                                            </Link>
                                            <span className="ml-2 text-xs text-muted-foreground tabular-nums">
                                                #{task.id}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {task.server ? (
                                                <>
                                                    {task.server.name}
                                                    <span className="ml-1.5 font-mono text-xs">
                                                        {task.server.ip_address}
                                                    </span>
                                                </>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <TaskStatusBadge
                                                status={task.status}
                                            />
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap text-muted-foreground">
                                            {timeAgo(
                                                task.started_at ??
                                                    task.created_at,
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap text-muted-foreground tabular-nums">
                                            {duration(
                                                task.started_at,
                                                task.finished_at,
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {tasks.last_page > 1 && (
                    <nav
                        className="flex items-center justify-between text-sm text-muted-foreground"
                        aria-label="Pagination"
                    >
                        <span>
                            Page {tasks.current_page} of {tasks.last_page}
                        </span>
                        <div className="flex gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={!tasks.prev_page_url}
                                asChild={!!tasks.prev_page_url}
                            >
                                {tasks.prev_page_url ? (
                                    <Link href={tasks.prev_page_url}>
                                        Newer
                                    </Link>
                                ) : (
                                    <span>Newer</span>
                                )}
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={!tasks.next_page_url}
                                asChild={!!tasks.next_page_url}
                            >
                                {tasks.next_page_url ? (
                                    <Link href={tasks.next_page_url}>
                                        Older
                                    </Link>
                                ) : (
                                    <span>Older</span>
                                )}
                            </Button>
                        </div>
                    </nav>
                )}
            </div>
        </>
    );
}

TasksIndex.layout = {
    breadcrumbs: [{ title: 'Activity', href: index() }],
};

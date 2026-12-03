import { Head, Link, usePoll } from '@inertiajs/react';
import { Activity, Server } from 'lucide-react';
import { useEffect, useState } from 'react';
import { EmptyState } from '@/components/kit/empty-state';
import { FilterChips } from '@/components/kit/filter-chips';
import { Monogram } from '@/components/kit/monogram';
import { PageHeader } from '@/components/kit/page-header';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { TaskStatusBadge } from '@/components/task-status-badge';
import { Button } from '@/components/ui/button';
import { duration, timeAgo } from '@/lib/format';
import { index, show } from '@/routes/tasks';
import type { Paginated, TaskStatus, TaskSummary } from '@/types';
import { isFinished } from '@/types/tasks';

const statusFilters: { value: 'all' | TaskStatus; label: string }[] = [
    { value: 'all', label: 'All' },
    { value: 'running', label: 'Running' },
    { value: 'pending', label: 'Queued' },
    { value: 'succeeded', label: 'Succeeded' },
    { value: 'failed', label: 'Failed' },
];

export default function TasksIndex({
    tasks,
}: Readonly<{ tasks: Paginated<TaskSummary> }>) {
    const [status, setStatus] = useState<'all' | TaskStatus>('all');
    const rows =
        status === 'all'
            ? tasks.data
            : tasks.data.filter((task) => task.status === status);
    const counts = (value: 'all' | TaskStatus) =>
        value === 'all'
            ? tasks.data.length
            : tasks.data.filter((task) => task.status === value).length;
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
            <div className="flex flex-1 flex-col gap-4">
                <PageHeader
                    title="Activity"
                    description="Every script the panel has run on your servers, newest first."
                />

                {tasks.data.length === 0 ? (
                    <EmptyState icon={Activity} title="Nothing has run yet">
                        When the panel connects to a server, deploys a site or
                        creates a database, the run and its full output appear
                        here.
                    </EmptyState>
                ) : (
                    <>
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <FilterChips
                                label="Filter by status"
                                value={status}
                                onChange={setStatus}
                                options={statusFilters
                                    .map((option) => ({
                                        ...option,
                                        count: counts(option.value),
                                    }))
                                    .filter(
                                        (option) =>
                                            option.value === 'all' ||
                                            option.count > 0 ||
                                            option.value === status,
                                    )}
                            />
                            <span className="text-[12.5px] text-muted-foreground tabular-nums">
                                {tasks.total.toLocaleString()}{' '}
                                {tasks.total === 1 ? 'task' : 'tasks'}
                                {tasks.last_page > 1 &&
                                    ` · counts are for this page`}
                            </span>
                        </div>

                        <Panel flush>
                            <div className="data-table-wrap">
                                <table className="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Task</th>
                                            <th scope="col">Server</th>
                                            <th scope="col">Status</th>
                                            <th scope="col">Started</th>
                                            <th scope="col" className="num">
                                                Duration
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.length === 0 && (
                                            <tr>
                                                <td
                                                    colSpan={5}
                                                    className="text-center text-muted-foreground"
                                                >
                                                    No tasks on this page have
                                                    this status.
                                                </td>
                                            </tr>
                                        )}
                                        {rows.map((task) => (
                                            <tr key={task.id}>
                                                <td>
                                                    <Link
                                                        href={show(task.id)}
                                                        className="group flex min-w-0 items-center gap-3"
                                                    >
                                                        <Monogram
                                                            name={task.name}
                                                            icon={Activity}
                                                        />
                                                        <span className="grid min-w-0 leading-[1.3]">
                                                            <b className="truncate font-semibold group-hover:text-lime-text">
                                                                {task.name}
                                                            </b>
                                                            <small className="text-[12px] text-muted-foreground tabular-nums">
                                                                #{task.id}
                                                            </small>
                                                        </span>
                                                    </Link>
                                                </td>
                                                <td className="whitespace-nowrap text-muted-foreground">
                                                    {task.server ? (
                                                        <span className="flex items-center gap-2">
                                                            <Server
                                                                className="size-3.5 shrink-0"
                                                                aria-hidden
                                                            />
                                                            {task.server.name}
                                                            <span className="font-mono text-xs">
                                                                {
                                                                    task.server
                                                                        .ip_address
                                                                }
                                                            </span>
                                                        </span>
                                                    ) : (
                                                        '—'
                                                    )}
                                                </td>
                                                <td>
                                                    <TaskStatusBadge
                                                        status={task.status}
                                                    />
                                                </td>
                                                <td className="whitespace-nowrap text-muted-foreground">
                                                    {timeAgo(
                                                        task.started_at ??
                                                            task.created_at,
                                                    )}
                                                </td>
                                                <td className="num whitespace-nowrap text-muted-foreground">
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
                            {tasks.last_page > 1 && (
                                <PanelFoot
                                    action={
                                        <nav
                                            className="flex gap-2"
                                            aria-label="Pagination"
                                        >
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                disabled={!tasks.prev_page_url}
                                                asChild={!!tasks.prev_page_url}
                                            >
                                                {tasks.prev_page_url ? (
                                                    <Link
                                                        href={
                                                            tasks.prev_page_url
                                                        }
                                                    >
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
                                                    <Link
                                                        href={
                                                            tasks.next_page_url
                                                        }
                                                    >
                                                        Older
                                                    </Link>
                                                ) : (
                                                    <span>Older</span>
                                                )}
                                            </Button>
                                        </nav>
                                    }
                                >
                                    Page {tasks.current_page} of{' '}
                                    {tasks.last_page}
                                </PanelFoot>
                            )}
                        </Panel>
                    </>
                )}
            </div>
        </>
    );
}

TasksIndex.layout = {
    breadcrumbs: [{ title: 'Activity', href: index() }],
};

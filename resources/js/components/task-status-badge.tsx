import { Tag } from '@/components/kit/tag';
import type { TagTone } from '@/components/kit/tag';
import type { TaskStatus } from '@/types';

const styles: Record<
    TaskStatus,
    { label: string; tone: TagTone; busy?: boolean }
> = {
    pending: { label: 'Queued', tone: 'muted' },
    running: { label: 'Running', tone: 'info', busy: true },
    succeeded: { label: 'Succeeded', tone: 'ok' },
    failed: { label: 'Failed', tone: 'bad' },
};

export function TaskStatusBadge({
    status,
    className,
}: Readonly<{ status: TaskStatus; className?: string }>) {
    const { label, tone, busy } = styles[status];

    return (
        <Tag tone={tone} busy={busy} className={className}>
            {label}
        </Tag>
    );
}

import { Tag } from '@/components/kit/tag';
import type { TagTone } from '@/components/kit/tag';
import type { BackupRun } from '@/types';

const styles: Record<
    BackupRun['status'],
    { label: string; tone: TagTone; busy?: boolean }
> = {
    running: { label: 'Running', tone: 'info', busy: true },
    succeeded: { label: 'Done', tone: 'ok' },
    failed: { label: 'Failed', tone: 'bad' },
};

export function BackupStatusBadge({
    status,
}: Readonly<{ status: BackupRun['status'] }>) {
    const { label, tone, busy } = styles[status];

    return (
        <Tag tone={tone} busy={busy}>
            {label}
        </Tag>
    );
}

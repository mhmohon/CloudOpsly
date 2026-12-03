import { Tag } from '@/components/kit/tag';
import type { TagTone } from '@/components/kit/tag';
import type { ServerStatus } from '@/types';

const styles: Record<
    ServerStatus,
    { label: string; tone: TagTone; busy?: boolean }
> = {
    connecting: { label: 'Connecting', tone: 'warn', busy: true },
    provisioning: { label: 'Provisioning', tone: 'info', busy: true },
    active: { label: 'Active', tone: 'ok' },
    failed: { label: 'Failed', tone: 'bad' },
    wiping: { label: 'Wiping', tone: 'bad', busy: true },
    wiped: { label: 'Wiped', tone: 'muted' },
};

export function ServerStatusBadge({
    status,
    className,
}: Readonly<{ status: ServerStatus; className?: string }>) {
    const { label, tone, busy } = styles[status];

    return (
        <Tag tone={tone} busy={busy} className={className}>
            {label}
        </Tag>
    );
}

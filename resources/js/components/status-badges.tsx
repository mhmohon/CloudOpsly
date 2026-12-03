import { Tag } from '@/components/kit/tag';
import type { TagTone } from '@/components/kit/tag';
import type { DeploymentStatus, SiteStatus } from '@/types';

type Status = { tone: TagTone; label: string; busy?: boolean };

const siteStatus: Record<SiteStatus, Status> = {
    creating: { tone: 'info', label: 'Setting up', busy: true },
    active: { tone: 'ok', label: 'Live' },
    failed: { tone: 'bad', label: 'Setup failed' },
    deleting: { tone: 'bad', label: 'Deleting', busy: true },
};

export function SiteStatusBadge({ status }: Readonly<{ status: SiteStatus }>) {
    const { tone, label, busy } = siteStatus[status];

    return (
        <Tag tone={tone} busy={busy}>
            {label}
        </Tag>
    );
}

const deploymentStatus: Record<DeploymentStatus, Status> = {
    waiting: { tone: 'info', label: 'Waiting for checks', busy: true },
    queued: { tone: 'muted', label: 'Queued' },
    running: { tone: 'info', label: 'Deploying', busy: true },
    succeeded: { tone: 'ok', label: 'Deployed' },
    failed: { tone: 'bad', label: 'Failed' },
    skipped: { tone: 'muted', label: 'Not deployed' },
};

export function DeploymentStatusBadge({
    status,
}: Readonly<{ status: DeploymentStatus }>) {
    const { tone, label, busy } = deploymentStatus[status];

    return (
        <Tag tone={tone} busy={busy}>
            {label}
        </Tag>
    );
}

const databaseStatus: Record<string, Status> = {
    creating: { tone: 'info', label: 'Creating', busy: true },
    active: { tone: 'ok', label: 'Ready' },
    failed: { tone: 'bad', label: 'Failed' },
    deleting: { tone: 'bad', label: 'Deleting', busy: true },
};

export function DatabaseStatusBadge({ status }: Readonly<{ status: string }>) {
    const { tone, label, busy } =
        databaseStatus[status] ?? databaseStatus.failed;

    return (
        <Tag tone={tone} busy={busy}>
            {label}
        </Tag>
    );
}

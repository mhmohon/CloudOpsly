import { Check, Clock, LoaderCircle, Trash2, X } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import type { DeploymentStatus, SiteStatus } from '@/types';

type Tone = 'muted' | 'busy' | 'good' | 'bad';

const tones: Record<Tone, { icon: typeof Check; className: string }> = {
    muted: { icon: Clock, className: 'text-muted-foreground' },
    busy: {
        icon: LoaderCircle,
        className:
            'border-blue-500/30 bg-blue-500/10 text-blue-700 dark:text-blue-300 [&>svg]:animate-spin',
    },
    good: {
        icon: Check,
        className:
            'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
    },
    bad: {
        icon: X,
        className:
            'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300',
    },
};

function StatusBadge({
    tone,
    label,
    icon,
    className,
}: Readonly<{
    tone: Tone;
    label: string;
    icon?: typeof Check;
    className?: string;
}>) {
    const { icon: ToneIcon, className: toneClass } = tones[tone];
    const Icon = icon ?? ToneIcon;

    return (
        <Badge variant="outline" className={cn(toneClass, className)}>
            <Icon aria-hidden />
            {label}
        </Badge>
    );
}

const siteStatus: Record<
    SiteStatus,
    { tone: Tone; label: string; icon?: typeof Check }
> = {
    creating: { tone: 'busy', label: 'Setting up' },
    active: { tone: 'good', label: 'Live' },
    failed: { tone: 'bad', label: 'Setup failed' },
    deleting: { tone: 'busy', label: 'Deleting', icon: Trash2 },
};

export function SiteStatusBadge({ status }: Readonly<{ status: SiteStatus }>) {
    return <StatusBadge {...siteStatus[status]} />;
}

const deploymentStatus: Record<
    DeploymentStatus,
    { tone: Tone; label: string }
> = {
    waiting: { tone: 'busy', label: 'Waiting for checks' },
    queued: { tone: 'muted', label: 'Queued' },
    running: { tone: 'busy', label: 'Deploying' },
    succeeded: { tone: 'good', label: 'Deployed' },
    failed: { tone: 'bad', label: 'Failed' },
    skipped: { tone: 'muted', label: 'Not deployed' },
};

export function DeploymentStatusBadge({
    status,
}: Readonly<{ status: DeploymentStatus }>) {
    return <StatusBadge {...deploymentStatus[status]} />;
}

const databaseStatus: Record<string, { tone: Tone; label: string }> = {
    creating: { tone: 'busy', label: 'Creating' },
    active: { tone: 'good', label: 'Ready' },
    failed: { tone: 'bad', label: 'Failed' },
    deleting: { tone: 'busy', label: 'Deleting' },
};

export function DatabaseStatusBadge({ status }: Readonly<{ status: string }>) {
    return (
        <StatusBadge {...(databaseStatus[status] ?? databaseStatus.failed)} />
    );
}

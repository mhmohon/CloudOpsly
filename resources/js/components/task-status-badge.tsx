import { Check, Clock, LoaderCircle, X } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import type { TaskStatus } from '@/types';

const styles: Record<
    TaskStatus,
    { label: string; icon: typeof Check; className: string }
> = {
    pending: {
        label: 'Queued',
        icon: Clock,
        className: 'text-muted-foreground',
    },
    running: {
        label: 'Running',
        icon: LoaderCircle,
        className:
            'border-blue-500/30 bg-blue-500/10 text-blue-700 dark:text-blue-300 [&>svg]:animate-spin',
    },
    succeeded: {
        label: 'Succeeded',
        icon: Check,
        className:
            'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
    },
    failed: {
        label: 'Failed',
        icon: X,
        className:
            'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300',
    },
};

export function TaskStatusBadge({
    status,
    className,
}: Readonly<{ status: TaskStatus; className?: string }>) {
    const { label, icon: Icon, className: tone } = styles[status];

    return (
        <Badge variant="outline" className={cn(tone, className)}>
            <Icon aria-hidden />
            {label}
        </Badge>
    );
}

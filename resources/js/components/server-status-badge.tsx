import { Check, Eraser, LoaderCircle, Plug, X } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import type { ServerStatus } from '@/types';

const styles: Record<
    ServerStatus,
    { label: string; icon: typeof Check; className: string }
> = {
    connecting: {
        label: 'Connecting',
        icon: Plug,
        className:
            'border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-300',
    },
    provisioning: {
        label: 'Provisioning',
        icon: LoaderCircle,
        className:
            'border-blue-500/30 bg-blue-500/10 text-blue-700 dark:text-blue-300 [&>svg]:animate-spin',
    },
    active: {
        label: 'Active',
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
    wiping: {
        label: 'Wiping',
        icon: LoaderCircle,
        className:
            'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300 [&>svg]:animate-spin',
    },
    wiped: {
        label: 'Wiped',
        icon: Eraser,
        className: 'border-muted-foreground/30 bg-muted text-muted-foreground',
    },
};

export function ServerStatusBadge({
    status,
    className,
}: Readonly<{ status: ServerStatus; className?: string }>) {
    const { label, icon: Icon, className: tone } = styles[status];

    return (
        <Badge variant="outline" className={cn(tone, className)}>
            <Icon aria-hidden />
            {label}
        </Badge>
    );
}

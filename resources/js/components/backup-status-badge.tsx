import { cn } from '@/lib/utils';
import type { BackupRun } from '@/types';

const styles: Record<BackupRun['status'], string> = {
    running: 'bg-sky-500/15 text-sky-800 dark:text-sky-300',
    succeeded: 'bg-emerald-500/15 text-emerald-800 dark:text-emerald-300',
    failed: 'bg-red-500/10 text-red-700 dark:text-red-300',
};

const labels: Record<BackupRun['status'], string> = {
    running: 'Running',
    succeeded: 'Done',
    failed: 'Failed',
};

export function BackupStatusBadge({
    status,
}: Readonly<{ status: BackupRun['status'] }>) {
    return (
        <span
            className={cn(
                'rounded px-1.5 py-0.5 text-[11px] font-medium',
                styles[status],
            )}
        >
            {labels[status]}
        </span>
    );
}

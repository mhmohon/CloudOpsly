import { cn } from '@/lib/utils';

/**
 * A rounded bar for a share of something, such as disk used. Turns amber past 75% and red
 * past 90% unless a tone is given.
 */
export function Meter({
    value,
    label,
    tone,
    className,
}: Readonly<{
    /** 0 to 100. */
    value: number;
    label: string;
    tone?: 'lime' | 'warn' | 'bad';
    className?: string;
}>) {
    const clamped = Math.max(0, Math.min(100, value));
    const resolved =
        tone ?? (clamped >= 90 ? 'bad' : clamped >= 75 ? 'warn' : 'lime');

    return (
        <span
            role="meter"
            aria-label={label}
            aria-valuenow={Math.round(clamped)}
            aria-valuemin={0}
            aria-valuemax={100}
            className={cn(
                'block h-2.5 overflow-hidden rounded-full bg-secondary shadow-[inset_0_0_0_1px_var(--border)]',
                className,
            )}
        >
            <i
                className={cn(
                    'block h-full rounded-full transition-[width] duration-700 ease-(--ease-out-soft)',
                    resolved === 'lime' && 'bg-lime',
                    resolved === 'warn' && 'bg-cat-3',
                    resolved === 'bad' && 'bg-err',
                )}
                style={{ width: `${clamped}%` }}
            />
        </span>
    );
}

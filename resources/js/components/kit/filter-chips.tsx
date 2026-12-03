import { cn } from '@/lib/utils';

/**
 * Filters over a list: outlined chips with a count, the chosen one filled lime.
 */
export function FilterChips<T extends string>({
    options,
    value,
    onChange,
    label,
    className,
}: Readonly<{
    options: readonly { value: T; label: string; count?: number }[];
    value: T;
    onChange: (value: T) => void;
    label: string;
    className?: string;
}>) {
    return (
        <div
            role="group"
            aria-label={label}
            className={cn('flex flex-wrap gap-2', className)}
        >
            {options.map((option) => {
                const on = option.value === value;

                return (
                    <button
                        key={option.value}
                        type="button"
                        aria-pressed={on}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'inline-flex h-8 items-center gap-1.5 rounded-[9px] px-3 text-[12.5px] font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            on
                                ? 'bg-lime text-primary-foreground'
                                : 'text-secondary-foreground/80 shadow-[inset_0_0_0_1px_var(--input)] hover:bg-wash hover:text-foreground',
                        )}
                    >
                        {option.label}
                        {option.count !== undefined && (
                            <span
                                className={cn(
                                    'ml-1 tabular-nums',
                                    on
                                        ? 'text-current'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {option.count}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

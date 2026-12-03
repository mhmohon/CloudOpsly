import { gsap } from 'gsap';
import { useLayoutEffect, useRef } from 'react';
import { reducedMotion } from '@/lib/motion';
import { cn } from '@/lib/utils';

/**
 * A short row of mutually exclusive options on a sunken track. A raised thumb sits under
 * the chosen one and slides to the next. Works as a radio group for keyboards and screen
 * readers: arrow keys move the choice.
 */
export function Segmented<T extends string>({
    options,
    value,
    onChange,
    label,
    size = 'md',
    className,
}: Readonly<{
    options: readonly (readonly [T, string])[];
    value: T;
    onChange: (value: T) => void;
    label: string;
    size?: 'sm' | 'md';
    className?: string;
}>) {
    const track = useRef<HTMLDivElement>(null);
    const thumb = useRef<HTMLSpanElement>(null);
    const placed = useRef(false);

    useLayoutEffect(() => {
        const bar = track.current;
        const marker = thumb.current;
        const current = bar?.querySelector<HTMLElement>(
            '[aria-checked="true"]',
        );

        if (!bar || !marker || !current) {
            return;
        }

        const place = (animate: boolean) => {
            const box = { x: current.offsetLeft, width: current.offsetWidth };

            if (animate && placed.current && !reducedMotion()) {
                gsap.to(marker, {
                    ...box,
                    duration: 0.4,
                    ease: 'expo.out',
                    overwrite: true,
                });
            } else {
                gsap.set(marker, box);
            }

            placed.current = true;
        };

        place(true);

        const observer = new ResizeObserver(() => place(false));
        observer.observe(bar);

        return () => observer.disconnect();
    }, [value]);

    const move = (by: number) => {
        const at = options.findIndex(([key]) => key === value);
        const next = options[(at + by + options.length) % options.length][0];
        onChange(next);
        requestAnimationFrame(() =>
            track.current
                ?.querySelector<HTMLElement>('[aria-checked="true"]')
                ?.focus(),
        );
    };

    return (
        <div
            ref={track}
            role="radiogroup"
            aria-label={label}
            className={cn(
                'relative inline-flex max-w-full shrink-0 overflow-x-auto rounded-[10px] bg-secondary p-[3px] shadow-[inset_0_0_0_1px_var(--border)]',
                className,
            )}
            onKeyDown={(event) => {
                if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
                    event.preventDefault();
                    move(1);
                } else if (
                    event.key === 'ArrowLeft' ||
                    event.key === 'ArrowUp'
                ) {
                    event.preventDefault();
                    move(-1);
                }
            }}
        >
            <span
                ref={thumb}
                aria-hidden
                className="absolute top-[3px] left-0 h-[calc(100%-6px)] rounded-[8px] bg-card shadow-[0_1px_2px_#0000001f] dark:bg-raised"
            />
            {options.map(([key, text]) => {
                const on = key === value;

                return (
                    <button
                        key={key}
                        type="button"
                        role="radio"
                        aria-checked={on}
                        tabIndex={on ? 0 : -1}
                        onClick={() => onChange(key)}
                        className={cn(
                            'relative z-[1] rounded-[8px] px-[11px] font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            size === 'md'
                                ? 'h-7 text-[12.5px]'
                                : 'h-6 text-[12px]',
                            on
                                ? 'text-foreground'
                                : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {text}
                    </button>
                );
            })}
        </div>
    );
}

import { gsap } from 'gsap';
import { useLayoutEffect, useRef } from 'react';
import { reducedMotion } from '@/lib/motion';
import { cn } from '@/lib/utils';

/**
 * Underline tabs. One lime line sits under the current tab and slides to the next.
 */
export function TabBar<T extends string>({
    tabs,
    value,
    onChange,
    label,
}: Readonly<{
    tabs: [T, string][];
    value: T;
    onChange: (value: T) => void;
    label: string;
}>) {
    const nav = useRef<HTMLElement>(null);
    const line = useRef<HTMLDivElement>(null);
    const placed = useRef(false);

    useLayoutEffect(() => {
        const bar = nav.current;
        const marker = line.current;
        const current = bar?.querySelector<HTMLElement>(
            '[aria-current="page"]',
        );

        if (!bar || !marker || !current) {
            return;
        }

        const place = (animate: boolean) => {
            const box = { x: current.offsetLeft, width: current.offsetWidth };

            if (animate && placed.current && !reducedMotion()) {
                gsap.to(marker, {
                    ...box,
                    duration: 0.45,
                    ease: 'expo.out',
                    overwrite: true,
                });
            } else {
                gsap.set(marker, box);
            }

            placed.current = true;
        };

        place(true);
        current.scrollIntoView({ block: 'nearest', inline: 'nearest' });

        const observer = new ResizeObserver(() => place(false));
        observer.observe(bar);

        return () => observer.disconnect();
    }, [value]);

    return (
        <nav
            ref={nav}
            className="relative flex gap-1 overflow-x-auto overflow-y-hidden border-b"
            aria-label={label}
        >
            {tabs.map(([key, text]) => (
                <button
                    key={key}
                    type="button"
                    onClick={() => onChange(key)}
                    aria-current={value === key ? 'page' : undefined}
                    className={cn(
                        'rounded-t-[9px] px-3 py-2.5 text-[13.5px] font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                        value === key
                            ? 'text-foreground'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {text}
                </button>
            ))}
            <div
                ref={line}
                aria-hidden
                className="pointer-events-none absolute bottom-0 left-0 h-0.5 rounded-full bg-lime"
            />
        </nav>
    );
}

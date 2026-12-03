import { gsap } from 'gsap';
import { useLayoutEffect, useRef } from 'react';
import { TabCount } from '@/components/kit/link-tabs';
import { reducedMotion } from '@/lib/motion';
import { cn } from '@/lib/utils';

/**
 * Underline tabs. One line sits under the current tab and slides to the next. A tab can
 * carry a count, such as how many items wait in it.
 */
export function TabBar<T extends string>({
    tabs,
    value,
    onChange,
    label,
}: Readonly<{
    tabs: [T, string, number?][];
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
            className="relative flex [scrollbar-width:none] gap-1 overflow-x-auto overflow-y-hidden border-b"
            aria-label={label}
        >
            {tabs.map(([key, text, count]) => (
                <button
                    key={key}
                    type="button"
                    onClick={() => onChange(key)}
                    aria-current={value === key ? 'page' : undefined}
                    className={cn(
                        'inline-flex h-[42px] items-center rounded-t-[9px] px-3 text-[13.5px] font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                        value === key
                            ? 'text-foreground'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {text}
                    {count !== undefined && <TabCount n={count} />}
                </button>
            ))}
            <div
                ref={line}
                aria-hidden
                className="pointer-events-none absolute bottom-0 left-0 h-0.5 rounded-full bg-foreground"
            />
        </nav>
    );
}

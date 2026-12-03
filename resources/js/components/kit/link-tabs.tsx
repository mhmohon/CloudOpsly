import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import { gsap } from 'gsap';
import { useLayoutEffect, useRef } from 'react';
import { reducedMotion } from '@/lib/motion';
import { cn } from '@/lib/utils';

export type LinkTab = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    current: boolean;
    count?: number;
};

/**
 * Underline tabs that are links to pages, such as the settings sections. The line slides
 * from the tab you left to the one you opened.
 */
export function LinkTabs({
    tabs,
    label,
}: Readonly<{ tabs: LinkTab[]; label: string }>) {
    const nav = useRef<HTMLElement>(null);
    const line = useRef<HTMLDivElement>(null);
    const active = tabs.find((tab) => tab.current)?.title;

    useLayoutEffect(() => {
        const bar = nav.current;
        const marker = line.current;
        const current = bar?.querySelector<HTMLElement>(
            '[aria-current="page"]',
        );

        if (!bar || !marker) {
            return;
        }

        if (!current) {
            gsap.set(marker, { autoAlpha: 0 });

            return;
        }

        const box = {
            x: current.offsetLeft,
            width: current.offsetWidth,
            autoAlpha: 1,
        };
        const previous = sessionStorage.getItem(`tabs:${label}`);

        // The layout remounts between pages, so start the line where it last was.
        if (previous && !reducedMotion()) {
            const [x, width] = previous.split(',').map(Number);
            gsap.fromTo(
                marker,
                { x, width, autoAlpha: 1 },
                { ...box, duration: 0.45, ease: 'expo.out' },
            );
        } else {
            gsap.set(marker, box);
        }

        sessionStorage.setItem(
            `tabs:${label}`,
            `${current.offsetLeft},${current.offsetWidth}`,
        );
        current.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [active, label]);

    return (
        <nav
            ref={nav}
            aria-label={label}
            className="relative flex [scrollbar-width:none] gap-1 overflow-x-auto overflow-y-hidden border-b"
        >
            {tabs.map((tab) => (
                <Link
                    key={tab.title}
                    href={tab.href}
                    prefetch
                    preserveScroll
                    aria-current={tab.current ? 'page' : undefined}
                    className={cn(
                        'inline-flex h-[42px] items-center rounded-t-[9px] px-3 text-[13.5px] font-semibold whitespace-nowrap transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                        tab.current
                            ? 'text-foreground'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {tab.title}
                    {tab.count !== undefined && <TabCount n={tab.count} />}
                </Link>
            ))}
            <div
                ref={line}
                aria-hidden
                className="pointer-events-none invisible absolute bottom-0 left-0 h-0.5 rounded-full bg-foreground"
            />
        </nav>
    );
}

export function TabCount({ n }: Readonly<{ n: number }>) {
    return (
        <span className="ml-2 grid h-5 min-w-[22px] place-items-center rounded-full bg-wash px-1.5 text-[11px] font-bold text-secondary-foreground/80 tabular-nums">
            {n}
        </span>
    );
}

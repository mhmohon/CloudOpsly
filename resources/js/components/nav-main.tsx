import { Link, usePage } from '@inertiajs/react';
import { gsap } from 'gsap';
import { useLayoutEffect, useRef } from 'react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { reducedMotion } from '@/lib/motion';
import { toUrl } from '@/lib/utils';
import type { NavGroup, NavItem } from '@/types';

/** The item the current page belongs to: the one whose path is the longest match. */
function currentItem(groups: NavGroup[], path: string): string | undefined {
    let best: { title: string; length: number } | undefined;

    for (const item of groups.flatMap((group) => group.items)) {
        const base =
            item.match ?? new URL(toUrl(item.href), 'http://x').pathname;

        if (
            (path === base || path.startsWith(`${base}/`)) &&
            base.length > (best?.length ?? -1)
        ) {
            best = { title: item.title, length: base.length };
        }
    }

    return best?.title;
}

export function NavMain({ groups }: Readonly<{ groups: NavGroup[] }>) {
    const path = usePage().url.split('?')[0];
    const active = currentItem(groups, path);
    const list = useRef<HTMLDivElement>(null);
    const pill = useRef<HTMLDivElement>(null);
    const placed = useRef(false);

    // One lime pill sits behind the current item and slides to the next one.
    useLayoutEffect(() => {
        const wrapper = list.current;
        const marker = pill.current;

        if (!wrapper || !marker) {
            return;
        }

        const place = (animate: boolean) => {
            const button = wrapper.querySelector<HTMLElement>(
                '[data-sidebar="menu-button"][data-active="true"]',
            );

            if (!button) {
                gsap.set(marker, { autoAlpha: 0 });
                placed.current = false;

                return;
            }

            // Layout offsets, not screen boxes: the sidebar's intro moves items with
            // transforms, and the pill must land where they settle.
            let x = 0;
            let y = 0;
            let el: HTMLElement | null = button;

            while (el && el !== wrapper) {
                x += el.offsetLeft;
                y += el.offsetTop;
                el = el.offsetParent as HTMLElement | null;
            }

            const box = {
                x,
                y,
                width: button.offsetWidth,
                height: button.offsetHeight,
                autoAlpha: 1,
            };

            if (animate && placed.current && !reducedMotion()) {
                gsap.to(marker, {
                    ...box,
                    duration: 0.5,
                    ease: 'expo.out',
                    overwrite: true,
                });
            } else {
                gsap.set(marker, box);
            }

            placed.current = true;
        };

        place(true);

        // Collapsing the sidebar to icons moves and resizes the items.
        const observer = new ResizeObserver(() => place(false));
        observer.observe(wrapper);

        return () => observer.disconnect();
    }, [active]);

    return (
        <div ref={list} className="relative">
            <div
                ref={pill}
                data-nav-pill
                aria-hidden
                className="pointer-events-none invisible absolute top-0 left-0 rounded-[11px] bg-lime-soft"
            />
            {groups.map((group, i) => (
                <SidebarGroup
                    key={group.title ?? i}
                    className="px-3.5 py-0 group-data-[collapsible=icon]:px-[18px]"
                >
                    {group.title && (
                        <SidebarGroupLabel className="mt-1 h-auto px-3 pt-[7px] pb-0.5 group-data-[collapsible=icon]:mt-1.5 group-data-[collapsible=icon]:mb-1.5 group-data-[collapsible=icon]:h-px group-data-[collapsible=icon]:bg-sidebar-border group-data-[collapsible=icon]:p-0 group-data-[collapsible=icon]:opacity-100">
                            <span className="group-data-[collapsible=icon]:hidden">
                                {group.title}
                            </span>
                        </SidebarGroupLabel>
                    )}
                    <SidebarMenu className="gap-px">
                        {group.items.map((item) => (
                            <Item
                                key={item.title}
                                item={item}
                                current={item.title === active}
                            />
                        ))}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </div>
    );
}

function Item({
    item,
    current,
}: Readonly<{ item: NavItem; current: boolean }>) {
    const inner = (
        <>
            {item.icon && <item.icon />}
            <span className="flex-1">{item.title}</span>
            {item.badge ? (
                <span className="grid h-5 min-w-[22px] place-items-center rounded-full bg-lime px-[7px] text-[11px] font-bold text-primary-foreground tabular-nums group-data-[collapsible=icon]:absolute group-data-[collapsible=icon]:top-2 group-data-[collapsible=icon]:right-2 group-data-[collapsible=icon]:size-2 group-data-[collapsible=icon]:min-w-0 group-data-[collapsible=icon]:p-0 group-data-[collapsible=icon]:text-[0px] group-data-[collapsible=icon]:shadow-[0_0_0_2px_var(--sidebar)]">
                    {item.badge}
                    <span className="sr-only"> open</span>
                </span>
            ) : item.live ? (
                <span className="inline-flex h-5 items-center gap-[5px] rounded-full bg-ok-tint pr-2 pl-[7px] text-[11px] font-bold text-ok group-data-[collapsible=icon]:hidden">
                    <i className="size-1.5 animate-pulse rounded-full bg-current" />
                    Live
                </span>
            ) : null}
        </>
    );

    return (
        <SidebarMenuItem>
            <SidebarMenuButton
                asChild
                isActive={current}
                tooltip={{ children: item.title }}
                className="text-sidebar-foreground hover:bg-secondary data-[active=true]:bg-transparent data-[active=true]:hover:bg-transparent"
            >
                {item.external ? (
                    <a href={toUrl(item.href)}>{inner}</a>
                ) : (
                    <Link
                        href={item.href}
                        prefetch
                        aria-current={current ? 'page' : undefined}
                    >
                        {inner}
                    </Link>
                )}
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}

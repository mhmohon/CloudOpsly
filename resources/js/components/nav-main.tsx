import { Link } from '@inertiajs/react';
import { gsap } from 'gsap';
import { useLayoutEffect, useRef } from 'react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { reducedMotion } from '@/lib/motion';
import type { NavItem } from '@/types';

export function NavMain({ items }: { items: NavItem[] }) {
    const { isCurrentUrl } = useCurrentUrl();
    const active = items.find((item) => isCurrentUrl(item.href))?.title;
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

            const from = wrapper.getBoundingClientRect();
            const to = button.getBoundingClientRect();
            const box = {
                x: to.left - from.left,
                y: to.top - from.top,
                width: to.width,
                height: to.height,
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
        <SidebarGroup className="px-2 py-0">
            <SidebarGroupLabel>Platform</SidebarGroupLabel>
            <div ref={list} className="relative">
                <div
                    ref={pill}
                    data-nav-pill
                    aria-hidden
                    className="pointer-events-none invisible absolute top-0 left-0 rounded-[11px] bg-lime-soft"
                />
                <SidebarMenu>
                    {items.map((item) => (
                        <SidebarMenuItem key={item.title}>
                            <SidebarMenuButton
                                asChild
                                isActive={isCurrentUrl(item.href)}
                                tooltip={{ children: item.title }}
                                className="data-[active=true]:bg-transparent data-[active=true]:hover:bg-transparent"
                            >
                                <Link href={item.href} prefetch>
                                    {item.icon && <item.icon />}
                                    <span>{item.title}</span>
                                </Link>
                            </SidebarMenuButton>
                            {item.badge ? (
                                <SidebarMenuBadge className="rounded-full bg-red-500/15 font-bold text-red-700 dark:text-red-300">
                                    {item.badge}
                                </SidebarMenuBadge>
                            ) : null}
                        </SidebarMenuItem>
                    ))}
                </SidebarMenu>
            </div>
        </SidebarGroup>
    );
}

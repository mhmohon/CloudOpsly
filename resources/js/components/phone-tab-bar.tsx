import { Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { Bell, Globe, LayoutGrid, Menu, Server } from 'lucide-react';
import { useSidebar } from '@/components/ui/sidebar';
import { cn, toUrl } from '@/lib/utils';
import { dashboard } from '@/routes';
import { index as alerts } from '@/routes/alerts';
import { index as servers } from '@/routes/servers';
import { index as sites } from '@/routes/sites';

/**
 * On phones the main sections sit in a bar at the bottom, within thumb reach. "More"
 * opens the full sidebar.
 */
export function PhoneTabBar() {
    const path = usePage().url.split('?')[0];
    const { openAlerts } = usePage().props;
    const { setOpenMobile } = useSidebar();
    const tabs: {
        title: string;
        href: string;
        icon: LucideIcon;
        badge?: number;
    }[] = [
        { title: 'Home', href: toUrl(dashboard()), icon: LayoutGrid },
        { title: 'Servers', href: toUrl(servers()), icon: Server },
        { title: 'Sites', href: toUrl(sites()), icon: Globe },
        {
            title: 'Alerts',
            href: toUrl(alerts()),
            icon: Bell,
            badge: openAlerts,
        },
    ];

    return (
        <nav
            aria-label="Main"
            className="fixed inset-x-0 bottom-0 z-30 border-t bg-background/92 pb-[env(safe-area-inset-bottom)] backdrop-blur-md md:hidden"
        >
            <ul className="grid h-16 grid-cols-5">
                {tabs.map((tab) => {
                    const current =
                        path === tab.href || path.startsWith(`${tab.href}/`);

                    return (
                        <li key={tab.title}>
                            <Link
                                href={tab.href}
                                aria-current={current ? 'page' : undefined}
                                className={cn(
                                    'relative flex h-full flex-col items-center justify-center gap-1 text-[11px] font-semibold',
                                    current
                                        ? 'text-lime-text'
                                        : 'text-muted-foreground',
                                )}
                            >
                                <span
                                    className={cn(
                                        'relative grid h-7 w-12 place-items-center rounded-full transition-colors',
                                        current && 'bg-lime-soft',
                                    )}
                                >
                                    <tab.icon
                                        className="size-[18px]"
                                        aria-hidden
                                    />
                                    {tab.badge ? (
                                        <span className="absolute top-0 right-2 grid h-4 min-w-4 place-items-center rounded-full bg-lime px-1 text-[10px] font-bold text-primary-foreground">
                                            {tab.badge}
                                        </span>
                                    ) : null}
                                </span>
                                {tab.title}
                            </Link>
                        </li>
                    );
                })}
                <li>
                    <button
                        type="button"
                        onClick={() => setOpenMobile(true)}
                        className="flex h-full w-full flex-col items-center justify-center gap-1 text-[11px] font-semibold text-muted-foreground"
                    >
                        <span className="grid h-7 w-12 place-items-center">
                            <Menu className="size-[18px]" aria-hidden />
                        </span>
                        More
                    </button>
                </li>
            </ul>
        </nav>
    );
}

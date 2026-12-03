import { usePage } from '@inertiajs/react';
import { Plus, Server } from 'lucide-react';
import { useLayoutEffect, useMemo, useRef } from 'react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { CommandPalette } from '@/components/command-palette';
import { PhoneTabBar } from '@/components/phone-tab-bar';
import type { PaletteEntry } from '@/components/command-palette';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { useNavigation } from '@/hooks/use-navigation';
import { pageEntrance, shellIntro } from '@/lib/motion';
import { toUrl } from '@/lib/utils';
import { create as createServer } from '@/routes/servers';
import { create as createSite } from '@/routes/sites';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const page = useRef<HTMLDivElement>(null);
    // A new page, not a poll or a form answer on the same one.
    const path = usePage().url.split('?')[0];
    const groups = useNavigation();
    const isAdmin = useIsAdmin();
    const actions = useMemo<PaletteEntry[]>(
        () => [
            {
                id: 'action:site',
                label: 'New site',
                section: 'Actions',
                icon: Plus,
                href: toUrl(createSite()),
            },
            ...(isAdmin
                ? [
                      {
                          id: 'action:server',
                          label: 'Connect a server',
                          section: 'Actions',
                          icon: Server,
                          href: toUrl(createServer()),
                      },
                  ]
                : []),
        ],
        [isAdmin],
    );

    // The layout stays mounted between pages, so the sidebar comes in once.
    useLayoutEffect(() => shellIntro(), []);

    useLayoutEffect(
        () => (page.current ? pageEntrance(page.current) : undefined),
        [path],
    );

    return (
        <AppShell variant="sidebar">
            <a
                href="#content"
                className="fixed top-3 left-3 z-[60] -translate-y-20 rounded-[11px] bg-lime px-3.5 py-2.5 font-semibold text-primary-foreground focus:translate-y-0"
            >
                Skip to content
            </a>
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <div
                    ref={page}
                    data-page
                    id="content"
                    className="mx-auto flex w-full max-w-[1576px] flex-1 flex-col px-4 pt-1.5 pb-28 md:px-7 md:pb-12"
                >
                    {children}
                </div>
            </AppContent>
            <PhoneTabBar />
            <CommandPalette groups={groups} actions={actions} />
        </AppShell>
    );
}

import { usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef } from 'react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { pageEntrance, shellIntro } from '@/lib/motion';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const page = useRef<HTMLDivElement>(null);
    // A new page, not a poll or a form answer on the same one.
    const path = usePage().url.split('?')[0];

    // The layout stays mounted between pages, so the sidebar comes in once.
    useLayoutEffect(() => shellIntro(), []);

    useLayoutEffect(
        () => (page.current ? pageEntrance(page.current) : undefined),
        [path],
    );

    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <div ref={page} className="contents" data-page>
                    {children}
                </div>
            </AppContent>
        </AppShell>
    );
}

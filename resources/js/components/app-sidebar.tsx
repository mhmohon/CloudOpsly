import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    Archive,
    Bell,
    Database,
    Gauge,
    Globe,
    KeyRound,
    LayoutGrid,
    Server,
    Users,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { AppVersion } from '@/components/app-version';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as alerts } from '@/routes/alerts';
import { index as backups } from '@/routes/backups';
import { index as databases } from '@/routes/databases';
import { index as servers } from '@/routes/servers';
import { index as sites } from '@/routes/sites';
import { edit as sshKeys } from '@/routes/ssh-keys';
import { index as activity } from '@/routes/tasks';
import { index as team } from '@/routes/team';
import { useIsAdmin } from '@/hooks/use-is-admin';
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    {
        title: 'Dashboard',
        href: dashboard(),
        icon: LayoutGrid,
    },
    {
        title: 'Servers',
        href: servers(),
        icon: Server,
    },
    {
        title: 'Sites',
        href: sites(),
        icon: Globe,
    },
    {
        title: 'Databases',
        href: databases(),
        icon: Database,
    },
    {
        title: 'Backups',
        href: backups(),
        icon: Archive,
    },
    {
        title: 'Alerts',
        href: alerts(),
        icon: Bell,
    },
    {
        title: 'SSH keys',
        href: sshKeys(),
        icon: KeyRound,
        adminOnly: true,
    },
    {
        title: 'Team',
        href: team(),
        icon: Users,
    },
    {
        title: 'Activity',
        href: activity(),
        icon: Activity,
    },
];

// Horizon's own dashboard, outside Inertia. Admin-only on the server too.
const footerNavItems: NavItem[] = [
    {
        title: 'Queue',
        href: '/horizon',
        icon: Gauge,
        adminOnly: true,
    },
];

export function AppSidebar() {
    const isAdmin = useIsAdmin();
    const { openAlerts } = usePage().props;
    const items = mainNavItems
        .filter((item) => isAdmin || !item.adminOnly)
        .map((item) =>
            item.title === 'Alerts' ? { ...item, badge: openAlerts } : item,
        );
    const footerItems = footerNavItems.filter(
        (item) => isAdmin || !item.adminOnly,
    );

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={items} />
            </SidebarContent>

            <SidebarFooter>
                {footerItems.length > 0 && (
                    <NavFooter items={footerItems} className="mt-auto" />
                )}
                <AppVersion />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}

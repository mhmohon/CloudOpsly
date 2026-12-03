import { usePage } from '@inertiajs/react';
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
    Settings,
    Users,
} from 'lucide-react';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { dashboard } from '@/routes';
import { index as alerts } from '@/routes/alerts';
import { index as backups } from '@/routes/backups';
import { index as databases } from '@/routes/databases';
import { edit as profile } from '@/routes/profile';
import { index as servers } from '@/routes/servers';
import { index as sites } from '@/routes/sites';
import { edit as sshKeys } from '@/routes/ssh-keys';
import { index as activity } from '@/routes/tasks';
import { index as team } from '@/routes/team';
import type { NavGroup } from '@/types';

/**
 * The panel's sections, grouped as the sidebar shows them. The search palette offers the
 * same pages. Items for owners and admins only are left out for everyone else.
 */
export function useNavigation(): NavGroup[] {
    const isAdmin = useIsAdmin();
    const { openAlerts, pulse, auth } = usePage().props;

    const groups: NavGroup[] = [
        {
            items: [
                { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
            ],
        },
        {
            title: 'Infrastructure',
            items: [
                { title: 'Servers', href: servers(), icon: Server },
                { title: 'Sites', href: sites(), icon: Globe },
                { title: 'Databases', href: databases(), icon: Database },
                { title: 'Backups', href: backups(), icon: Archive },
            ],
        },
        {
            title: 'Monitoring',
            items: [
                {
                    title: 'Alerts',
                    href: alerts(),
                    icon: Bell,
                    badge: openAlerts,
                },
                {
                    title: 'Activity',
                    href: activity(),
                    icon: Activity,
                    live: (pulse?.running ?? 0) > 0,
                },
                {
                    title: 'Queue',
                    href: '/horizon',
                    icon: Gauge,
                    adminOnly: true,
                    // The queue carries every workspace's jobs.
                    panelAdminOnly: true,
                    external: true,
                },
            ],
        },
        {
            title: 'Workspace',
            items: [
                { title: 'Team', href: team(), icon: Users },
                {
                    title: 'SSH keys',
                    href: sshKeys(),
                    icon: KeyRound,
                    adminOnly: true,
                },
                {
                    title: 'Settings',
                    href: profile(),
                    icon: Settings,
                    match: '/settings',
                },
            ],
        },
    ];

    return groups
        .map((group) => ({
            ...group,
            items: group.items.filter(
                (item) =>
                    (isAdmin || !item.adminOnly) &&
                    (auth.isPanelAdmin || !item.panelAdminOnly),
            ),
        }))
        .filter((group) => group.items.length > 0);
}

import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** Shown only to owners and admins. */
    adminOnly?: boolean;
    /** Only for owners and admins of the panel owner's workspace. */
    panelAdminOnly?: boolean;
    /** A count shown beside the title, such as open alerts. */
    badge?: number;
    /** A green "Live" chip beside the title, while something runs. */
    live?: boolean;
    /** The path this item stays current under, when wider than its own link. */
    match?: string;
    /** A link out of the app, such as Horizon: opened with a full page load. */
    external?: boolean;
};

export type NavGroup = {
    /** Shown above the group. The first group may have none. */
    title?: string;
    items: NavItem[];
};

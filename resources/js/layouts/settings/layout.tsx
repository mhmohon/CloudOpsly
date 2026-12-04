import type { LucideIcon } from 'lucide-react';
import type { PropsWithChildren, ReactNode } from 'react';
import { LinkTabs } from '@/components/kit/link-tabs';
import { PageHeader } from '@/components/kit/page-header';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { cn } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { index as backupStorage } from '@/routes/backup-storage';
import { edit as editDns } from '@/routes/dns';
import { show as github } from '@/routes/github';
import { edit as editMonitoring } from '@/routes/monitoring';
import { edit as editNotifications } from '@/routes/notifications';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { edit as editSshKeys } from '@/routes/ssh-keys';
import { index as team } from '@/routes/team';
import type { NavItem } from '@/types';

const sidebarNavItems: NavItem[] = [
    {
        title: 'Profile',
        href: edit(),
        icon: null,
    },
    {
        title: 'Security',
        href: editSecurity(),
        icon: null,
    },
    {
        title: 'SSH keys',
        href: editSshKeys(),
        icon: null,
        adminOnly: true,
    },
    {
        title: 'Team',
        href: team(),
        icon: null,
    },
    {
        title: 'Appearance',
        href: editAppearance(),
        icon: null,
    },
    {
        title: 'GitHub',
        href: github(),
        icon: null,
        adminOnly: true,
    },
    {
        title: 'DNS',
        href: editDns(),
        icon: null,
        adminOnly: true,
    },
    {
        title: 'Notifications',
        href: editNotifications(),
        icon: null,
        adminOnly: true,
    },
    {
        title: 'Monitoring',
        href: editMonitoring(),
        icon: null,
        adminOnly: true,
    },
    {
        title: 'Backup storage',
        href: backupStorage(),
        icon: null,
        adminOnly: true,
    },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const isAdmin = useIsAdmin();

    const tabs = sidebarNavItems
        .filter((item) => isAdmin || !item.adminOnly)
        .map((item) => ({
            title: item.title,
            href: item.href,
            current: isCurrentOrParentUrl(item.href),
        }));

    return (
        <div className="flex flex-1 flex-col gap-4">
            <PageHeader
                title="Settings"
                description="Your account, your team, how the panel connects to GitHub, and where alerts and backups go"
            />

            <LinkTabs tabs={tabs} label="Settings" />

            <div className="flex min-w-0 flex-col gap-4 pt-1">{children}</div>
        </div>
    );
}

/*
 * Small pieces the settings pages share, so every section is built the same way.
 */

/** The row at the foot of a form panel: a muted status on the left, the buttons on the right. */
export function FormFoot({
    status,
    children,
    className,
}: Readonly<{
    status?: ReactNode;
    children: ReactNode;
    className?: string;
}>) {
    return (
        <div
            className={cn(
                'mt-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-3',
                className,
            )}
        >
            <p
                className="min-w-0 text-[12.5px] text-muted-foreground"
                aria-live="polite"
            >
                {status}
            </p>
            <div className="ml-auto flex flex-wrap items-center gap-2">
                {children}
            </div>
        </div>
    );
}

/** "Unsaved changes" or "Everything is saved", for a form that knows whether it changed. */
export function saveStatus({
    dirty,
    processing = false,
    saved = false,
    idle = 'Everything is saved',
}: Readonly<{
    dirty: boolean;
    processing?: boolean;
    /** Just saved: shown for a moment after a successful save. */
    saved?: boolean;
    /** What to say when nothing has changed. */
    idle?: string;
}>): string {
    if (processing) {
        return 'Saving…';
    }

    if (dirty) {
        return 'Unsaved changes';
    }

    return saved ? 'Saved' : idle;
}

/**
 * A setting on one line: what it does on the left, its switch or checkbox on the right.
 * Rows stack on hairlines.
 */
export function FieldInline({
    title,
    description,
    htmlFor,
    icon: Icon,
    children,
    className,
}: Readonly<{
    title: ReactNode;
    description?: ReactNode;
    htmlFor?: string;
    icon?: LucideIcon;
    children: ReactNode;
    className?: string;
}>) {
    return (
        <div
            className={cn(
                'flex items-center gap-3 border-t py-3 first:border-t-0 first:pt-0',
                className,
            )}
        >
            {Icon && (
                <span
                    aria-hidden
                    className="grid size-8 shrink-0 place-items-center rounded-[9px] bg-secondary text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)]"
                >
                    <Icon className="size-4" />
                </span>
            )}
            <div className="min-w-0 flex-1">
                <label
                    htmlFor={htmlFor}
                    className="block text-[13.5px] leading-snug font-semibold"
                >
                    {title}
                </label>
                {description && (
                    <div className="mt-0.5 text-[12.5px] text-muted-foreground">
                        {description}
                    </div>
                )}
            </div>
            <div className="shrink-0">{children}</div>
        </div>
    );
}

/** An on/off switch. A real button with role="switch", so labels and keyboards work. */
export function Switch({
    id,
    checked,
    onCheckedChange,
    disabled,
    label,
}: Readonly<{
    id?: string;
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
    disabled?: boolean;
    /** For a switch without a visible label. */
    label?: string;
}>) {
    return (
        <button
            id={id}
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            disabled={disabled}
            onClick={() => onCheckedChange(!checked)}
            className={cn(
                'relative inline-flex h-6 w-[42px] shrink-0 items-center rounded-full p-[3px] transition-colors duration-200 focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-card focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50',
                checked
                    ? 'bg-lime'
                    : 'bg-secondary shadow-[inset_0_0_0_1px_var(--border)]',
            )}
        >
            <span
                aria-hidden
                className={cn(
                    'size-[18px] rounded-full shadow-[0_1px_2px_#00000033] transition-[translate,background-color] duration-200 ease-(--ease-out-soft)',
                    checked
                        ? 'translate-x-[18px] bg-white'
                        : 'translate-x-0 bg-muted-foreground/60',
                )}
            />
        </button>
    );
}

/** A sunken key/value tile, for facts such as an app's owner or a webhook address. */
export function Fact({
    label,
    children,
    className,
}: Readonly<{ label: string; children: ReactNode; className?: string }>) {
    return (
        <div
            className={cn(
                'min-w-0 rounded-[14px] bg-secondary p-3.5 shadow-[inset_0_0_0_1px_var(--border)]',
                className,
            )}
        >
            <dt className="text-[12px] text-muted-foreground">{label}</dt>
            <dd className="mt-1 text-[14px] font-semibold break-words">
                {children}
            </dd>
        </div>
    );
}

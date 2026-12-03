import { Link, usePage } from '@inertiajs/react';
import {
    Bell,
    ChevronRight,
    Database,
    Globe,
    Moon,
    Plus,
    Server,
    Sun,
} from 'lucide-react';
import { Fragment } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SidebarTrigger } from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useAppearance } from '@/hooks/use-appearance';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { cn } from '@/lib/utils';
import { index as alerts } from '@/routes/alerts';
import { index as databases } from '@/routes/databases';
import { create as createServer } from '@/routes/servers';
import { create as createSite } from '@/routes/sites';
import { index as activity } from '@/routes/tasks';
import type { BreadcrumbItem } from '@/types';

/**
 * The bar above every page: where you are on the left; on the right, how the servers are
 * doing, the theme, open alerts, and a menu for adding things.
 */
export function AppSidebarHeader({
    breadcrumbs = [],
}: Readonly<{ breadcrumbs?: BreadcrumbItem[] }>) {
    return (
        <header
            data-top-bar
            className="sticky top-0 z-20 bg-background/90 backdrop-blur-md supports-[backdrop-filter]:bg-background/80"
        >
            <div className="mx-auto flex h-[68px] max-w-[1576px] items-center gap-3 px-4 md:px-7">
                <SidebarTrigger className="-ml-1 size-10 md:hidden" />
                <Crumbs items={breadcrumbs} />
                <div className="ml-auto flex items-center gap-2">
                    <LiveChip />
                    <ThemeButton />
                    <AlertsButton />
                    <NewMenu />
                </div>
            </div>
        </header>
    );
}

function Crumbs({ items }: Readonly<{ items: BreadcrumbItem[] }>) {
    if (items.length === 0) {
        return null;
    }

    return (
        <nav aria-label="Breadcrumb" className="min-w-0">
            <ol className="flex min-w-0 items-center gap-2.5 text-[13.5px] whitespace-nowrap text-muted-foreground">
                {items.map((item, i) => {
                    const last = i === items.length - 1;

                    return (
                        <Fragment key={i}>
                            <li
                                className={cn(
                                    'min-w-0',
                                    // On phones only the page you are on fits.
                                    !last && 'hidden sm:block',
                                )}
                            >
                                {last ? (
                                    <span
                                        aria-current="page"
                                        className="block truncate font-semibold text-foreground"
                                    >
                                        {item.title}
                                    </span>
                                ) : (
                                    <Link
                                        href={item.href}
                                        className="block truncate transition-colors hover:text-foreground"
                                    >
                                        {item.title}
                                    </Link>
                                )}
                            </li>
                            {!last && (
                                <li
                                    aria-hidden
                                    className="hidden opacity-70 sm:block"
                                >
                                    <ChevronRight className="size-3.5" />
                                </li>
                            )}
                        </Fragment>
                    );
                })}
            </ol>
        </nav>
    );
}

function LiveChip() {
    const { pulse } = usePage().props;

    if (!pulse || pulse.servers === 0) {
        return null;
    }

    const allUp = pulse.online === pulse.servers;

    return (
        <Link
            href={pulse.running > 0 ? activity() : alerts()}
            className="hidden h-10 items-center gap-2 rounded-[11px] bg-card pr-3 pl-[11px] text-[12.5px] font-semibold whitespace-nowrap shadow-[inset_0_0_0_1px_var(--input)] transition-colors hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none lg:inline-flex"
        >
            <span
                className="live-dot"
                style={
                    allUp ? undefined : { ['--dot' as string]: 'var(--warn)' }
                }
                aria-hidden
            />
            <span>
                <b className="font-bold tabular-nums">{pulse.online}</b>
                {pulse.online === pulse.servers
                    ? ''
                    : ` of ${pulse.servers}`}{' '}
                {pulse.servers === 1 ? 'server' : 'servers'} online
                {pulse.running > 0 && (
                    <span className="text-muted-foreground">
                        {' · '}
                        <b className="font-bold text-foreground tabular-nums">
                            {pulse.running}
                        </b>{' '}
                        running
                    </span>
                )}
            </span>
        </Link>
    );
}

function ThemeButton() {
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const dark = resolvedAppearance === 'dark';
    const label = dark ? 'Switch to light theme' : 'Switch to dark theme';

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    variant="outline"
                    size="icon"
                    aria-label={label}
                    onClick={() => updateAppearance(dark ? 'light' : 'dark')}
                    className="bg-transparent"
                >
                    {dark ? <Sun aria-hidden /> : <Moon aria-hidden />}
                </Button>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

function AlertsButton() {
    const { openAlerts } = usePage().props;
    const label =
        openAlerts > 0
            ? `${openAlerts} open ${openAlerts === 1 ? 'alert' : 'alerts'}`
            : 'Alerts';

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Button
                    asChild
                    variant="outline"
                    size="icon"
                    className="relative bg-transparent"
                >
                    <Link href={alerts()} aria-label={label}>
                        <Bell aria-hidden />
                        {openAlerts > 0 && (
                            <span
                                aria-hidden
                                className="absolute top-[3px] right-[3px] grid h-4 min-w-4 place-items-center rounded-full bg-lime px-1 text-[10px] font-bold text-primary-foreground shadow-[0_0_0_2px_var(--background)]"
                            >
                                {openAlerts > 99 ? '99+' : openAlerts}
                            </span>
                        )}
                    </Link>
                </Button>
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

function NewMenu() {
    const isAdmin = useIsAdmin();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button aria-label="Add something new">
                    <Plus aria-hidden />
                    <span className="hidden sm:inline">New</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-56">
                <DropdownMenuItem asChild>
                    <Link href={createSite()}>
                        <Globe aria-hidden />
                        New site
                    </Link>
                </DropdownMenuItem>
                {isAdmin && (
                    <DropdownMenuItem asChild>
                        <Link href={createServer()}>
                            <Server aria-hidden />
                            Connect a server
                        </Link>
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem asChild>
                    <Link href={databases({ query: { new: 1 } })}>
                        <Database aria-hidden />
                        New database
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

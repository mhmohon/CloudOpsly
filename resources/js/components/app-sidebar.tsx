import { Link } from '@inertiajs/react';
import { Search } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { AppVersion } from '@/components/app-version';
import { openPalette } from '@/components/command-palette';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarTrigger,
} from '@/components/ui/sidebar';
import { useNavigation } from '@/hooks/use-navigation';
import { dashboard } from '@/routes';

export function AppSidebar() {
    const groups = useNavigation();

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader className="gap-0 px-3.5 pt-4 pb-0 group-data-[collapsible=icon]:px-3">
                <div className="flex h-[41px] items-center justify-between gap-2 px-0.5 group-data-[collapsible=icon]:h-auto group-data-[collapsible=icon]:flex-col group-data-[collapsible=icon]:gap-2.5 group-data-[collapsible=icon]:p-0">
                    <Link
                        href={dashboard()}
                        prefetch
                        className="flex min-w-0 items-center gap-2.5 rounded-[11px] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <AppLogo />
                    </Link>
                    <SidebarTrigger className="hidden size-8 shrink-0 rounded-[9px] text-muted-foreground shadow-[inset_0_0_0_1px_var(--input)] hover:text-foreground md:inline-flex" />
                </div>

                <button
                    type="button"
                    onClick={openPalette}
                    className="mt-2.5 flex h-10 items-center gap-2.5 rounded-[11px] bg-secondary pr-[7px] pl-3 text-[13.5px] text-muted-foreground shadow-[inset_0_0_0_1px_var(--border)] transition-colors group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:p-0 hover:bg-raised hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <Search className="size-4 shrink-0" aria-hidden />
                    <span className="flex-1 text-left whitespace-nowrap group-data-[collapsible=icon]:sr-only">
                        Search…
                    </span>
                    <kbd className="grid h-6 place-items-center rounded-[7px] bg-wash px-1.5 text-[11px] font-semibold text-secondary-foreground/80 shadow-[inset_0_0_0_1px_var(--border)] group-data-[collapsible=icon]:hidden">
                        ⌘K
                    </kbd>
                </button>
            </SidebarHeader>

            <SidebarContent className="mt-2.5 [scrollbar-width:none] gap-0">
                <NavMain groups={groups} />
            </SidebarContent>

            <SidebarFooter className="gap-1 px-3.5 pt-0 pb-3.5 group-data-[collapsible=icon]:px-3">
                <AppVersion />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}

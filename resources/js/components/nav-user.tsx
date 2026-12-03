import { usePage } from '@inertiajs/react';
import { ChevronsUpDown } from 'lucide-react';
import { Monogram } from '@/components/kit/monogram';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useSidebar } from '@/components/ui/sidebar';
import { UserMenuContent } from '@/components/user-menu-content';
import { useIsMobile } from '@/hooks/use-mobile';

const roles = { owner: 'Owner', admin: 'Admin', user: 'Member' } as const;

/** Who is signed in, at the foot of the sidebar. Opens the account menu. */
export function NavUser() {
    const { auth } = usePage().props;
    const { state } = useSidebar();
    const isMobile = useIsMobile();

    if (!auth.user) {
        return null;
    }

    return (
        <div className="mt-1 border-t pt-3">
            <DropdownMenu>
                <DropdownMenuTrigger
                    className="group flex w-full items-center gap-2.5 rounded-[11px] px-[7px] py-1 text-left text-muted-foreground outline-none group-data-[collapsible=icon]:justify-center group-data-[collapsible=icon]:px-0 hover:bg-secondary focus-visible:ring-2 focus-visible:ring-ring data-[state=open]:bg-secondary"
                    data-test="sidebar-menu-button"
                >
                    <span className="relative">
                        <Monogram name={auth.user.name} round />
                        <span
                            aria-hidden
                            className="absolute right-0 bottom-0 size-[9px] rounded-full bg-pos shadow-[0_0_0_2px_var(--sidebar)]"
                        />
                    </span>
                    <span className="grid min-w-0 flex-1 leading-tight group-data-[collapsible=icon]:hidden">
                        <b className="truncate text-[13.5px] font-semibold text-foreground group-hover:text-lime-text">
                            {auth.user.name}
                        </b>
                        <small className="truncate text-[12px]">
                            {roles[auth.user.role] ?? auth.user.role}
                        </small>
                    </span>
                    <ChevronsUpDown
                        className="size-4 shrink-0 group-data-[collapsible=icon]:hidden"
                        aria-hidden
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    className="w-(--radix-dropdown-menu-trigger-width) min-w-56"
                    align="end"
                    side={
                        isMobile
                            ? 'bottom'
                            : state === 'collapsed'
                              ? 'right'
                              : 'top'
                    }
                >
                    <UserMenuContent user={auth.user} />
                </DropdownMenuContent>
            </DropdownMenu>
        </div>
    );
}

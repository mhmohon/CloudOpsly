import { usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { cn } from '@/lib/utils';

/** The lime mark on its own: a rounded square with a soft glow. */
export function AppLogoMark({ className }: Readonly<{ className?: string }>) {
    return (
        <span
            className={cn(
                'grid size-[38px] shrink-0 place-items-center rounded-[11px] bg-lime text-primary-foreground shadow-lime',
                className,
            )}
        >
            <AppLogoIcon className="size-6" />
        </span>
    );
}

/** The mark with the panel's name and what it is. */
export default function AppLogo({
    subtitle = 'Servers · sites · deploys',
}: Readonly<{ subtitle?: string }>) {
    const { name } = usePage().props;

    return (
        <>
            <AppLogoMark />
            <span className="grid min-w-0 leading-[1.1] group-data-[collapsible=icon]:hidden">
                <b className="truncate text-[20px] font-semibold tracking-[-0.02em]">
                    {name}
                </b>
                <small className="mt-[3px] truncate text-[11px] text-sidebar-foreground/80">
                    {subtitle}
                </small>
            </span>
        </>
    );
}

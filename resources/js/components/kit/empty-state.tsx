import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** What a list shows when it has nothing in it yet: what goes here, and how to add one. */
export function EmptyState({
    icon: Icon,
    title,
    children,
    action,
    className,
}: Readonly<{
    icon: LucideIcon;
    title: string;
    children?: ReactNode;
    action?: ReactNode;
    className?: string;
}>) {
    return (
        <div
            data-animate
            className={cn(
                'flex flex-col items-center gap-3 rounded-xl border bg-card px-6 py-16 text-center shadow-card',
                className,
            )}
        >
            <span className="grid size-12 place-items-center rounded-[14px] bg-lime-soft text-lime-text">
                <Icon className="size-5" aria-hidden />
            </span>
            <p className="mt-1 text-[17px] font-semibold tracking-[-0.01em]">
                {title}
            </p>
            {children && (
                <div className="max-w-md text-sm text-muted-foreground">
                    {children}
                </div>
            )}
            {action && <div className="mt-2">{action}</div>}
        </div>
    );
}

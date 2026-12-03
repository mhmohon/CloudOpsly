import type { ComponentProps, ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * A card with the panel's header: a 15px title, a muted line under it, and a control on
 * the right. Most of every page is made of these.
 */
export function Panel({
    title,
    description,
    action,
    children,
    className,
    bodyClassName,
    flush = false,
    ...props
}: Readonly<
    Omit<ComponentProps<'section'>, 'title'> & {
        title?: ReactNode;
        description?: ReactNode;
        action?: ReactNode;
        /** Let the body run to the card's edges, for tables and row lists. */
        flush?: boolean;
        bodyClassName?: string;
    }
>) {
    const hasHead = title || description || action;

    return (
        <section
            data-slot="card"
            className={cn(
                'relative min-w-0 rounded-xl border bg-card text-card-foreground shadow-card',
                flush ? 'pt-[18px]' : 'px-5 pt-[18px] pb-5',
                className,
            )}
            {...props}
        >
            {hasHead && (
                <div
                    className={cn(
                        'mb-3.5 flex items-start justify-between gap-3',
                        flush && 'px-5',
                    )}
                >
                    <div className="min-w-0">
                        {title && (
                            <h2 className="flex items-center gap-2 text-[15px] leading-tight font-semibold tracking-[-0.005em]">
                                {title}
                            </h2>
                        )}
                        {description && (
                            <div className="mt-1 text-[12.5px] text-muted-foreground">
                                {description}
                            </div>
                        )}
                    </div>
                    {action && (
                        <div className="flex shrink-0 items-center gap-2">
                            {action}
                        </div>
                    )}
                </div>
            )}
            <div className={bodyClassName}>{children}</div>
        </section>
    );
}

/** A muted line at the foot of a panel: a note on the left, an action on the right. */
export function PanelFoot({
    children,
    action,
    className,
}: Readonly<{ children?: ReactNode; action?: ReactNode; className?: string }>) {
    return (
        <div
            className={cn(
                'flex min-h-12 items-center justify-between gap-3 border-t px-5 py-2 text-[12.5px] text-muted-foreground',
                className,
            )}
        >
            <div className="min-w-0">{children}</div>
            {action}
        </div>
    );
}

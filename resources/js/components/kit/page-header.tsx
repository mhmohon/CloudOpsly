import type { ReactNode } from 'react';
import { RevealText } from '@/components/reveal-text';
import { cn } from '@/lib/utils';

/**
 * The top of every page: a large title that the page entrance reveals letter by letter,
 * a muted line under it, and the page's actions on the right, aligned to the title's foot.
 */
export function PageHeader({
    title,
    description,
    actions,
    eyebrow,
    className,
}: Readonly<{
    title: string;
    description?: ReactNode;
    actions?: ReactNode;
    /** A small line above the title, such as a status tag. */
    eyebrow?: ReactNode;
    className?: string;
}>) {
    return (
        <header
            className={cn(
                'flex flex-wrap items-end justify-between gap-x-6 gap-y-4 pt-2',
                className,
            )}
        >
            <div className="min-w-0">
                {eyebrow && <div className="mb-3">{eyebrow}</div>}
                <h1 className="text-[clamp(26px,2.6vw,38px)] leading-[1.04] font-semibold tracking-[-0.025em] break-words">
                    <RevealText text={title} />
                </h1>
                {description && (
                    <div className="mt-2 text-[14px] text-muted-foreground">
                        {description}
                    </div>
                )}
            </div>
            {actions && (
                <div className="flex flex-wrap items-center gap-2">
                    {actions}
                </div>
            )}
        </header>
    );
}

import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

const tones = {
    ok: 'bg-ok-tint text-ok',
    bad: 'bg-err-tint text-err',
    warn: 'bg-warn-tint text-warn',
    info: 'bg-info-tint text-info',
    lime: 'bg-lime-soft text-lime-text',
    muted: 'bg-wash text-secondary-foreground/80',
} as const;

export type TagTone = keyof typeof tones;

/**
 * A small status label: a tinted chip with a square dot. The words say the status; the
 * colour only backs them up. A busy tag's dot pulses.
 */
export function Tag({
    tone,
    children,
    busy = false,
    className,
}: Readonly<{
    tone: TagTone;
    children: ReactNode;
    busy?: boolean;
    className?: string;
}>) {
    return (
        <span
            className={cn(
                'inline-flex h-[22px] shrink-0 items-center gap-1.5 rounded-[7px] px-2 text-[12px] font-semibold whitespace-nowrap',
                tones[tone],
                className,
            )}
        >
            <i
                aria-hidden
                className={cn(
                    'size-1.5 rounded-[2px] bg-current',
                    busy && 'animate-pulse',
                )}
            />
            {children}
        </span>
    );
}

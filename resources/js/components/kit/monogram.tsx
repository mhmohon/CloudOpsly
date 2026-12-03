import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

const softs = [
    'bg-cat-1-soft text-cat-1',
    'bg-cat-2-soft text-cat-2',
    'bg-cat-3-soft text-cat-3',
    'bg-cat-4-soft text-cat-4',
    'bg-cat-5-soft text-cat-5',
];

/** The same name always gets the same tint. */
function toneFor(seed: string): string {
    let hash = 0;

    for (const char of seed) {
        hash = (hash * 31 + char.charCodeAt(0)) >>> 0;
    }

    return softs[hash % softs.length];
}

export function initials(name: string): string {
    const words = name
        .trim()
        .split(/[\s._@-]+/)
        .filter(Boolean);

    return (
        (words.length > 1
            ? words[0][0] + words[1][0]
            : (words[0] ?? '?').slice(0, 2)
        ).toUpperCase() || '?'
    );
}

/**
 * A rounded square that stands for a thing in a list: a server, a site, a database. Shows
 * an icon when given one, otherwise the name's initials.
 */
export function Monogram({
    name,
    icon: Icon,
    round = false,
    size = 'md',
    className,
}: Readonly<{
    name: string;
    icon?: LucideIcon;
    /** Round, for people. */
    round?: boolean;
    size?: 'sm' | 'md';
    className?: string;
}>) {
    return (
        <span
            aria-hidden
            className={cn(
                'grid shrink-0 place-items-center font-bold tracking-[0.02em]',
                size === 'md'
                    ? 'size-9 text-[12px]'
                    : 'size-[26px] text-[10px]',
                round ? 'rounded-full' : 'rounded-[10px]',
                toneFor(name),
                className,
            )}
        >
            {Icon ? (
                <Icon className={size === 'md' ? 'size-4' : 'size-3.5'} />
            ) : (
                initials(name)
            )}
        </span>
    );
}

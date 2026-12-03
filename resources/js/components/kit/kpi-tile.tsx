import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useId } from 'react';
import { cn } from '@/lib/utils';

const tints = {
    lime: 'bg-kpi-1',
    blue: 'bg-kpi-2',
    amber: 'bg-kpi-3',
    green: 'bg-kpi-4',
} as const;

export type KpiTone = keyof typeof tints;

/**
 * A tinted figure at the top of a page: what it counts, the number, a line of context,
 * and, when there is a series to draw, a small area chart behind it.
 */
export function KpiTile({
    tone,
    icon: Icon,
    label,
    value,
    foot,
    series,
    href,
}: Readonly<{
    tone: KpiTone;
    icon?: LucideIcon;
    label: string;
    value: ReactNode;
    foot?: ReactNode;
    /** Oldest first. Drawn only with two or more points. */
    series?: number[];
    href?: NonNullable<InertiaLinkProps['href']>;
}>) {
    const body = (
        <>
            {series && series.length > 1 && <Spark points={series} />}
            <div className="relative flex items-center gap-2 text-[12.5px] whitespace-nowrap text-secondary-foreground/80">
                {Icon && <Icon className="size-4 opacity-80" aria-hidden />}
                {label}
            </div>
            <div className="relative mt-2 text-[22px] leading-tight font-semibold tracking-[-0.01em] tabular-nums">
                {value}
            </div>
            {foot && (
                <div className="relative mt-3 flex items-center gap-2.5 truncate text-[12.5px] text-secondary-foreground/80">
                    {foot}
                </div>
            )}
        </>
    );
    const className = cn(
        'relative block min-h-[124px] min-w-0 overflow-hidden rounded-xl border px-[18px] pt-4 pb-3.5',
        tints[tone],
    );

    if (href) {
        return (
            <Link
                href={href}
                data-animate
                className={cn(
                    className,
                    'transition-[transform,box-shadow] duration-300 ease-(--ease-out-soft) hover:-translate-y-0.5 hover:shadow-card-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                )}
            >
                {body}
            </Link>
        );
    }

    return (
        <div data-animate className={className}>
            {body}
        </div>
    );
}

/** A row of tiles: four across on wide screens, two on tablets, one on phones. */
export function KpiRow({ children }: Readonly<{ children: ReactNode }>) {
    return (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {children}
        </div>
    );
}

/** An area chart that fills the right half of a tile. Decoration: the figure carries the meaning. */
function Spark({ points }: Readonly<{ points: number[] }>) {
    const id = useId();
    // Averaged with the neighbours, so the shape reads as a trend rather than noise.
    points = points.map((_, i) => {
        const near = points.slice(Math.max(0, i - 1), i + 2);

        return near.reduce((a, b) => a + b, 0) / near.length;
    });
    const width = 120;
    const height = 56;
    const max = Math.max(...points);
    const min = Math.min(...points);
    const span = max - min || 1;
    const step = width / (points.length - 1);
    const xy = points.map(
        (p, i) =>
            [
                i * step,
                height - 4 - ((p - min) / span) * (height - 10),
            ] as const,
    );
    // A gentle curve through the points.
    const line = xy
        .map(([x, y], i) => {
            if (i === 0) {
                return `M${x},${y}`;
            }

            const [px, py] = xy[i - 1];
            const mx = (px + x) / 2;

            return `C${mx},${py} ${mx},${y} ${x},${y}`;
        })
        .join(' ');

    return (
        <svg
            viewBox={`0 0 ${width} ${height}`}
            preserveAspectRatio="none"
            aria-hidden
            className="pointer-events-none absolute right-0 bottom-0 h-[62%] w-[55%] text-foreground"
        >
            <defs>
                <linearGradient id={id} x1="0" x2="0" y1="0" y2="1">
                    <stop
                        offset="0"
                        stopColor="currentColor"
                        stopOpacity="0.16"
                    />
                    <stop offset="1" stopColor="currentColor" stopOpacity="0" />
                </linearGradient>
            </defs>
            <path
                d={`${line} L${width},${height} L0,${height} Z`}
                fill={`url(#${id})`}
            />
            <path
                d={line}
                fill="none"
                stroke="currentColor"
                strokeOpacity="0.7"
                strokeWidth="1.5"
                vectorEffect="non-scaling-stroke"
            />
        </svg>
    );
}

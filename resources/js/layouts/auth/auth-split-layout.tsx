import { Link } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { Archive, BellRing, GitBranch, Users } from 'lucide-react';
import { useId, useLayoutEffect, useRef } from 'react';
import AppLogo from '@/components/app-logo';
import { RevealText } from '@/components/reveal-text';
import { pageEntrance } from '@/lib/motion';
import { cn } from '@/lib/utils';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

const features: {
    tint: string;
    icon: LucideIcon;
    title: string;
    text: string;
}[] = [
    {
        tint: 'bg-kpi-1',
        icon: GitBranch,
        title: 'Push to deploy',
        text: 'A push to your branch goes live, with zero downtime.',
    },
    {
        tint: 'bg-kpi-2',
        icon: Archive,
        title: 'Backups',
        text: 'Databases and files, on a schedule, to your own storage.',
    },
    {
        tint: 'bg-kpi-3',
        icon: BellRing,
        title: 'Alerts',
        text: 'Full disks, failed deploys and missed pushes, as they happen.',
    },
    {
        tint: 'bg-kpi-4',
        icon: Users,
        title: 'One team',
        text: 'Invite people as admins or members of the panel.',
    },
];

/**
 * Signing in and the other account pages: the form on the left, and on wide screens a
 * panel on the right that says what the panel does.
 */
export default function AuthSplitLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const page = useRef<HTMLDivElement>(null);

    useLayoutEffect(
        () => (page.current ? pageEntrance(page.current) : undefined),
        [title],
    );

    return (
        <div
            ref={page}
            className="grid min-h-dvh bg-background lg:grid-cols-[minmax(0,1fr)_minmax(0,1.08fr)]"
        >
            <div className="flex min-w-0 flex-col px-6 py-6 sm:px-10 lg:px-14">
                <Link
                    href={home()}
                    className="flex w-fit items-center gap-2.5 rounded-[11px] focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <AppLogo subtitle="Server control panel" />
                </Link>

                <main id="content" className="flex flex-1 items-center py-12">
                    <div className="mx-auto w-full max-w-[400px]">
                        <h1 className="text-[clamp(28px,3vw,38px)] leading-[1.06] font-semibold tracking-[-0.025em]">
                            <RevealText text={title ?? ''} />
                        </h1>
                        {description && (
                            <p className="mt-2.5 text-[14px] text-muted-foreground">
                                {description}
                            </p>
                        )}
                        <div data-animate className="mt-8">
                            {children}
                        </div>
                    </div>
                </main>

                <p className="text-[12px] text-muted-foreground">
                    Your servers, your keys. Nothing leaves your infrastructure.
                </p>
            </div>

            <aside
                aria-label="About the panel"
                className="relative m-3 hidden min-w-0 flex-col justify-between overflow-hidden rounded-[24px] border bg-card p-10 shadow-card lg:flex xl:p-12"
            >
                <Backdrop />

                <div className="relative max-w-[520px]">
                    <span className="inline-flex h-7 items-center gap-2 rounded-full bg-lime-soft px-3 text-[12px] font-bold text-lime-text">
                        <span className="live-dot" aria-hidden />
                        Self-hosted
                    </span>
                    <p className="mt-6 text-[clamp(30px,2.8vw,44px)] leading-[1.05] font-semibold tracking-[-0.03em]">
                        Every server, site and deploy in one calm place.
                    </p>
                    <p className="mt-4 max-w-[420px] text-[15px] text-muted-foreground">
                        Connect an Ubuntu server, pick a repository, and ship.
                        The panel sets up Nginx, PHP, databases and SSL for you.
                    </p>
                </div>

                <ul className="relative mt-10 grid grid-cols-2 gap-3">
                    {features.map((feature) => (
                        <li
                            key={feature.title}
                            data-animate
                            className={cn(
                                'rounded-xl border px-[18px] pt-4 pb-[18px]',
                                feature.tint,
                            )}
                        >
                            <feature.icon
                                className="size-[18px] opacity-80"
                                aria-hidden
                            />
                            <p className="mt-3 text-[15px] font-semibold">
                                {feature.title}
                            </p>
                            <p className="mt-1 text-[12.5px] leading-snug text-secondary-foreground/80">
                                {feature.text}
                            </p>
                        </li>
                    ))}
                </ul>
            </aside>
        </div>
    );
}

/** A faint grid and a rising lime line behind the panel's words. Decoration only. */
function Backdrop() {
    const id = useId();
    const line =
        'M0,300 C90,292 150,286 230,262 C310,238 360,250 440,206 C520,162 560,176 640,118 C700,76 740,70 800,40';

    return (
        <svg
            aria-hidden
            viewBox="0 0 800 340"
            preserveAspectRatio="none"
            className="pointer-events-none absolute inset-x-0 top-[18%] h-[52%] w-full text-lime"
        >
            <defs>
                <linearGradient id={`${id}-fill`} x1="0" x2="0" y1="0" y2="1">
                    <stop
                        offset="0"
                        stopColor="currentColor"
                        stopOpacity="0.18"
                    />
                    <stop offset="1" stopColor="currentColor" stopOpacity="0" />
                </linearGradient>
            </defs>
            {[60, 140, 220, 300].map((y) => (
                <line
                    key={y}
                    x1="0"
                    x2="800"
                    y1={y}
                    y2={y}
                    stroke="var(--border)"
                    strokeDasharray="3 6"
                />
            ))}
            <path d={`${line} L800,340 L0,340 Z`} fill={`url(#${id}-fill)`} />
            <path
                d={line}
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                vectorEffect="non-scaling-stroke"
            />
        </svg>
    );
}

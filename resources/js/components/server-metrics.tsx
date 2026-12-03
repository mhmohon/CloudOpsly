import { useEffect, useRef, useState } from 'react';
import { Spinner } from '@/components/ui/spinner';
import { requestJson } from '@/lib/json';
import { cn } from '@/lib/utils';
import { metrics as metricsRoute } from '@/routes/servers';
import type { MetricPoint } from '@/types';

type Range = '1h' | '24h' | '7d' | '30d';

type MetricsResponse = {
    range: Range;
    from: string;
    to: string;
    points: MetricPoint[];
    thresholds: { cpu: number; memory: number; disk: number };
};

type Series = {
    key: 'cpu' | 'memory' | 'disk' | 'load';
    title: string;
    unit: string;
    percent: boolean;
};

const SERIES: Series[] = [
    { key: 'cpu', title: 'CPU busy', unit: '%', percent: true },
    { key: 'memory', title: 'Memory in use', unit: '%', percent: true },
    { key: 'disk', title: 'Fullest disk', unit: '%', percent: true },
    { key: 'load', title: 'Load (1 min)', unit: '', percent: false },
];

const RANGES: { value: Range; label: string }[] = [
    { value: '1h', label: '1 hour' },
    { value: '24h', label: '24 hours' },
    { value: '7d', label: '7 days' },
    { value: '30d', label: '30 days' },
];

/** Readings come every five minutes; a gap longer than this means the server was not reached. */
const GAP_FACTOR = 3;

/**
 * CPU, memory, disk and load over time, from the monitor's readings. Four small charts
 * share one time axis, and hovering one shows the same moment on all of them.
 */
export function ServerMetrics({ serverId }: Readonly<{ serverId: number }>) {
    const [range, setRange] = useState<Range>('24h');
    const [data, setData] = useState<MetricsResponse | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [hover, setHover] = useState<number | null>(null);
    const [table, setTable] = useState(false);

    useEffect(() => {
        let cancelled = false;

        function load() {
            setLoading(true);
            requestJson<MetricsResponse>(
                metricsRoute(serverId, { query: { range } }).url,
            )
                .then((body) => {
                    if (!cancelled) {
                        setData(body);
                        setError(null);
                    }
                })
                .catch((e: Error) => !cancelled && setError(e.message))
                .finally(() => !cancelled && setLoading(false));
        }

        load();
        const timer = window.setInterval(load, 5 * 60 * 1000);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [serverId, range]);

    const points = data?.points ?? [];

    return (
        <section className="rounded-xl border bg-card p-5 shadow-card [--viz-series:#257de0] lg:col-span-2 dark:[--viz-series:#338ced]">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <h2 className="flex items-center gap-2 font-medium">
                    Monitoring
                    {loading && <Spinner className="size-3.5" />}
                </h2>
                <div className="flex flex-wrap items-center gap-2">
                    <div
                        className="inline-flex rounded-md border p-0.5 text-xs"
                        role="group"
                        aria-label="Time range"
                    >
                        {RANGES.map((option) => (
                            <button
                                key={option.value}
                                type="button"
                                onClick={() => setRange(option.value)}
                                aria-pressed={range === option.value}
                                className={cn(
                                    'rounded px-2.5 py-1 transition-colors',
                                    range === option.value
                                        ? 'bg-muted font-medium text-foreground'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                    <button
                        type="button"
                        onClick={() => setTable(!table)}
                        className="text-xs text-muted-foreground underline-offset-2 hover:underline"
                    >
                        {table ? 'Show charts' : 'Show as table'}
                    </button>
                </div>
            </div>

            {error && (
                <p className="text-sm text-red-600 dark:text-red-400">
                    {error}
                </p>
            )}

            {!error && data && points.length === 0 && (
                <p className="rounded-lg border border-dashed p-5 text-sm text-muted-foreground">
                    No readings yet. The panel reads this server every five
                    minutes while the scheduler runs, so the charts fill in from
                    the next reading.
                </p>
            )}

            {data && points.length > 0 && table && (
                <MetricsTable points={points} />
            )}

            {data && points.length > 0 && !table && (
                <div className="grid gap-x-6 gap-y-5 sm:grid-cols-2">
                    {SERIES.map((series) => (
                        <Chart
                            key={series.key}
                            series={series}
                            data={data}
                            hover={hover}
                            onHover={setHover}
                        />
                    ))}
                </div>
            )}
        </section>
    );
}

const HEIGHT = 112;
const PAD = { top: 8, right: 8, bottom: 20, left: 34 };

function Chart({
    series,
    data,
    hover,
    onHover,
}: Readonly<{
    series: Series;
    data: MetricsResponse;
    hover: number | null;
    onHover: (time: number | null) => void;
}>) {
    const ref = useRef<HTMLDivElement>(null);
    const width = useWidth(ref);
    const points = data.points;
    const from = new Date(data.from).getTime();
    const to = new Date(data.to).getTime();
    const values = points.map((p) => p[series.key]);
    const known = values.filter((v): v is number => v !== null);
    const latest = known.at(-1) ?? null;
    const peak = known.length ? Math.max(...known) : null;
    const threshold = series.percent
        ? data.thresholds[series.key as 'cpu' | 'memory' | 'disk']
        : null;
    const max = series.percent ? 100 : niceMax(peak ?? 1);

    const plotW = Math.max(0, width - PAD.left - PAD.right);
    const plotH = HEIGHT - PAD.top - PAD.bottom;
    const x = (t: number) => PAD.left + ((t - from) / (to - from)) * plotW;
    const y = (v: number) => PAD.top + plotH - (Math.min(v, max) / max) * plotH;

    // Lines break where readings are missing, rather than bridging an outage.
    const times = points.map((p) => new Date(p.t).getTime());
    const step = medianStep(times);
    const segments: [number, number][][] = [];
    let current: [number, number][] = [];
    points.forEach((_, i) => {
        const value = values[i];
        const gap = i > 0 && times[i] - times[i - 1] > step * GAP_FACTOR;
        if (value === null || gap) {
            if (current.length) {
                segments.push(current);
            }
            current = [];
        }
        if (value !== null) {
            current.push([x(times[i]), y(value)]);
        }
    });
    if (current.length) {
        segments.push(current);
    }

    const nearest =
        hover === null
            ? null
            : times.reduce(
                  (best, t, i) =>
                      Math.abs(t - hover) < Math.abs(times[best] - hover)
                          ? i
                          : best,
                  0,
              );
    const hoverValue = nearest !== null ? values[nearest] : null;
    const hoverX = nearest !== null ? x(times[nearest]) : null;

    function move(event: React.PointerEvent<SVGSVGElement>) {
        const box = event.currentTarget.getBoundingClientRect();
        const px = event.clientX - box.left;
        if (px < PAD.left || px > width - PAD.right) {
            onHover(null);
            return;
        }
        onHover(from + ((px - PAD.left) / plotW) * (to - from));
    }

    const format = (v: number) =>
        series.percent ? `${Math.round(v)}%` : v.toFixed(2);

    return (
        <div>
            <div className="mb-1 flex items-baseline justify-between gap-3 text-sm">
                <span className="text-muted-foreground">{series.title}</span>
                <span className="tabular-nums">
                    <span className="font-medium">
                        {latest !== null ? format(latest) : '—'}
                    </span>
                    {peak !== null && (
                        <span className="ml-2 text-xs text-muted-foreground">
                            peak {format(peak)}
                        </span>
                    )}
                </span>
            </div>
            <div ref={ref} className="relative">
                {width > 0 && (
                    <svg
                        width={width}
                        height={HEIGHT}
                        className="block touch-none overflow-visible"
                        onPointerMove={move}
                        onPointerLeave={() => onHover(null)}
                        role="img"
                        aria-label={`${series.title}: latest ${latest !== null ? format(latest) : 'unknown'}, peak ${peak !== null ? format(peak) : 'unknown'}`}
                    >
                        {[0, max / 2, max].map((tick) => (
                            <g key={tick}>
                                <line
                                    x1={PAD.left}
                                    x2={width - PAD.right}
                                    y1={y(tick)}
                                    y2={y(tick)}
                                    className="stroke-border"
                                    strokeWidth={1}
                                />
                                <text
                                    x={PAD.left - 6}
                                    y={y(tick)}
                                    dy="0.32em"
                                    textAnchor="end"
                                    className="fill-muted-foreground text-[10px] tabular-nums"
                                >
                                    {series.percent
                                        ? `${tick}%`
                                        : tick.toFixed(tick < 10 ? 1 : 0)}
                                </text>
                            </g>
                        ))}
                        {threshold !== null && (
                            <line
                                x1={PAD.left}
                                x2={width - PAD.right}
                                y1={y(threshold)}
                                y2={y(threshold)}
                                className="stroke-amber-500/70"
                                strokeWidth={1}
                                strokeDasharray="4 3"
                            >
                                <title>Alert at {threshold}%</title>
                            </line>
                        )}
                        {segments.map((segment, i) => (
                            <g key={i}>
                                <path
                                    d={
                                        `M${segment[0][0]},${y(0)} ` +
                                        segment
                                            .map(([px, py]) => `L${px},${py}`)
                                            .join(' ') +
                                        ` L${segment[segment.length - 1][0]},${y(0)} Z`
                                    }
                                    fill="var(--viz-series)"
                                    fillOpacity={0.1}
                                />
                                <path
                                    d={segment
                                        .map(
                                            ([px, py], j) =>
                                                `${j ? 'L' : 'M'}${px},${py}`,
                                        )
                                        .join(' ')}
                                    fill="none"
                                    stroke="var(--viz-series)"
                                    strokeWidth={2}
                                    strokeLinejoin="round"
                                    strokeLinecap="round"
                                />
                                {segment.length === 1 && (
                                    <circle
                                        cx={segment[0][0]}
                                        cy={segment[0][1]}
                                        r={3}
                                        fill="var(--viz-series)"
                                    />
                                )}
                            </g>
                        ))}
                        <text
                            x={PAD.left}
                            y={HEIGHT - 4}
                            className="fill-muted-foreground text-[10px]"
                        >
                            {timeLabel(to - from)}
                        </text>
                        <text
                            x={width - PAD.right}
                            y={HEIGHT - 4}
                            textAnchor="end"
                            className="fill-muted-foreground text-[10px]"
                        >
                            now
                        </text>
                        {hoverX !== null && (
                            <g pointerEvents="none">
                                <line
                                    x1={hoverX}
                                    x2={hoverX}
                                    y1={PAD.top}
                                    y2={PAD.top + plotH}
                                    className="stroke-muted-foreground/60"
                                    strokeWidth={1}
                                />
                                {hoverValue !== null && (
                                    <circle
                                        cx={hoverX}
                                        cy={y(hoverValue)}
                                        r={4}
                                        fill="var(--viz-series)"
                                        className="stroke-background"
                                        strokeWidth={2}
                                    />
                                )}
                            </g>
                        )}
                    </svg>
                )}
                {hoverX !== null && nearest !== null && (
                    <div
                        className="pointer-events-none absolute top-0 z-10 rounded-md border bg-popover px-2 py-1 text-xs whitespace-nowrap shadow-sm"
                        style={{
                            left: Math.min(
                                Math.max(hoverX - 60, 0),
                                Math.max(width - 120, 0),
                            ),
                        }}
                    >
                        <span className="font-medium tabular-nums">
                            {hoverValue !== null
                                ? format(hoverValue)
                                : 'No reading'}
                        </span>
                        <span className="ml-1.5 text-muted-foreground">
                            {new Date(times[nearest]).toLocaleString(
                                undefined,
                                {
                                    month: 'short',
                                    day: 'numeric',
                                    hour: '2-digit',
                                    minute: '2-digit',
                                },
                            )}
                        </span>
                    </div>
                )}
            </div>
        </div>
    );
}

function MetricsTable({ points }: Readonly<{ points: MetricPoint[] }>) {
    const rows = [...points].reverse().slice(0, 288);

    return (
        <div className="max-h-80 overflow-auto rounded-lg border">
            <table className="w-full text-left text-xs tabular-nums">
                <thead className="sticky top-0 bg-background text-muted-foreground">
                    <tr>
                        <th className="px-3 py-2 font-medium">Time</th>
                        {SERIES.map((s) => (
                            <th
                                key={s.key}
                                className="px-3 py-2 text-right font-medium"
                            >
                                {s.title}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {rows.map((point) => (
                        <tr key={point.t}>
                            <td className="px-3 py-1.5">
                                {new Date(point.t).toLocaleString()}
                            </td>
                            {SERIES.map((s) => {
                                const v = point[s.key];
                                return (
                                    <td
                                        key={s.key}
                                        className="px-3 py-1.5 text-right"
                                    >
                                        {v === null
                                            ? '—'
                                            : s.percent
                                              ? `${Math.round(v)}%`
                                              : v.toFixed(2)}
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function useWidth(ref: React.RefObject<HTMLDivElement | null>): number {
    const [width, setWidth] = useState(0);

    useEffect(() => {
        const element = ref.current;
        if (!element) {
            return;
        }
        const observer = new ResizeObserver(([entry]) =>
            setWidth(Math.floor(entry.contentRect.width)),
        );
        observer.observe(element);

        return () => observer.disconnect();
    }, [ref]);

    return width;
}

function niceMax(value: number): number {
    const steps = [0.5, 1, 2, 4, 8, 16, 32, 64, 128];

    return steps.find((s) => s >= value * 1.1) ?? Math.ceil(value * 1.1);
}

function medianStep(times: number[]): number {
    if (times.length < 2) {
        return 5 * 60 * 1000;
    }
    const steps = times
        .slice(1)
        .map((t, i) => t - times[i])
        .sort((a, b) => a - b);

    return steps[Math.floor(steps.length / 2)] || 5 * 60 * 1000;
}

function timeLabel(span: number): string {
    const hours = Math.round(span / 3_600_000);

    return hours <= 24
        ? `${hours} ${hours === 1 ? 'hour' : 'hours'} ago`
        : `${Math.round(hours / 24)} days ago`;
}

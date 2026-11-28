const relative = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

const units: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31_536_000],
    ['month', 2_592_000],
    ['day', 86_400],
    ['hour', 3_600],
    ['minute', 60],
];

export function timeAgo(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000);

    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size) {
            return relative.format(Math.round(seconds / size), unit);
        }
    }

    return 'just now';
}

/**
 * Time between two instants, or from `start` until now when `end` is null.
 */
export function duration(start: string | null, end: string | null): string {
    if (!start) {
        return '—';
    }

    const total = Math.max(
        0,
        Math.round(
            ((end ? new Date(end).getTime() : Date.now()) -
                new Date(start).getTime()) /
                1000,
        ),
    );
    const minutes = Math.floor(total / 60);
    const seconds = total % 60;

    return minutes > 0 ? `${minutes}m ${seconds}s` : `${seconds}s`;
}

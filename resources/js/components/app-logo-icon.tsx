import type { SVGAttributes } from 'react';

/** The panel's mark: two chevrons rising, a deploy going up. Drawn in currentColor. */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2.2"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden
            {...props}
        >
            <path d="m6 13 6-6 6 6" />
            <path d="m6 19 6-6 6 6" opacity=".55" />
        </svg>
    );
}

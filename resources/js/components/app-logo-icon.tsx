import type { SVGAttributes } from 'react';

/**
 * The panel's mark: a cloud with a chevron rising out of it, a deploy going up.
 * Drawn in currentColor; the favicons in public/ use the same path.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden {...props}>
            <path
                fillRule="evenodd"
                d="M6.5 19.5a4.5 4.5 0 0 1-.42-8.98 6 6 0 0 1 11.55-1.3A5.15 5.15 0 0 1 17.35 19.5ZM12 9.4l-4.6 4.6 1.6 1.6 3-3 3 3 1.6-1.6Z"
            />
        </svg>
    );
}

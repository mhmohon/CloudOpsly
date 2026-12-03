import { gsap } from 'gsap';

/**
 * The panel's motion, in one place. Every entrance animates *from* a start state to where
 * the element already is, and clears what it set, so content is never left hidden or
 * offset if an animation is cut short. Nothing moves for people who ask for reduced motion.
 */

export function reducedMotion(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
}

export function finePointer(): boolean {
    return (
        typeof window !== 'undefined' &&
        window.matchMedia('(hover: hover) and (pointer: fine)').matches
    );
}

/** What a page is built from: cards and bordered panels. Only the outermost ones move. */
const BLOCKS =
    '[data-slot="card"], .rounded-xl.border, .rounded-2xl.border, [data-animate]';

const MAX_BLOCKS = 24;
const MAX_ROWS = 16;

/**
 * Bring a page in: its title letter by letter, then its cards one after another, then the
 * first rows of its tables. Returns a function that undoes it.
 */
export function pageEntrance(root: HTMLElement): () => void {
    if (reducedMotion()) {
        return () => {};
    }

    const ctx = gsap.context(() => {
        const chars = root.querySelectorAll('.reveal-char');
        const blocks = Array.from(root.querySelectorAll<HTMLElement>(BLOCKS))
            .filter((el) => !el.parentElement?.closest(BLOCKS))
            .slice(0, MAX_BLOCKS);
        const rows = Array.from(
            root.querySelectorAll<HTMLElement>('table tbody > tr'),
        ).slice(0, MAX_ROWS);

        const tl = gsap.timeline();

        if (chars.length > 0) {
            tl.from(
                chars,
                {
                    yPercent: 115,
                    rotation: 6,
                    duration: 0.85,
                    ease: 'power4.out',
                    stagger: 0.022,
                    clearProps: 'transform',
                },
                0,
            );
        }

        if (blocks.length > 0) {
            tl.from(
                blocks,
                {
                    opacity: 0,
                    y: 26,
                    scale: 0.985,
                    duration: 0.8,
                    ease: 'expo.out',
                    stagger: 0.06,
                    clearProps: 'transform,opacity',
                },
                0.08,
            );
        }

        if (rows.length > 0) {
            tl.from(
                rows,
                {
                    opacity: 0,
                    y: 12,
                    duration: 0.6,
                    ease: 'power3.out',
                    stagger: 0.035,
                    clearProps: 'transform,opacity',
                },
                0.25,
            );
        }
    }, root);

    return () => ctx.revert();
}

/**
 * Bring in the cards of a part of a page that just appeared, such as a tab's panel.
 */
export function sectionEntrance(root: HTMLElement): () => void {
    if (reducedMotion()) {
        return () => {};
    }

    const ctx = gsap.context(() => {
        const blocks = Array.from(root.querySelectorAll<HTMLElement>(BLOCKS))
            .filter((el) => !el.parentElement?.closest(BLOCKS))
            .slice(0, MAX_BLOCKS);

        gsap.from(blocks.length > 0 ? blocks : root.children, {
            opacity: 0,
            y: 14,
            duration: 0.55,
            ease: 'expo.out',
            stagger: 0.045,
            clearProps: 'transform,opacity',
        });
    }, root);

    return () => ctx.revert();
}

/**
 * The first time the panel opens: the sidebar slides in and its parts follow, then the top
 * bar drops into place. Returns a function that undoes it.
 */
export function shellIntro(): () => void {
    if (reducedMotion()) {
        return () => {};
    }

    const ctx = gsap.context(() => {
        const side = document.querySelector<HTMLElement>(
            '[data-slot="sidebar"] [data-sidebar="sidebar"]',
        );
        const tl = gsap.timeline();

        // The mobile sidebar is a sheet that is closed at first: nothing to show.
        if (side && side.offsetParent !== null) {
            tl.from(
                side,
                {
                    x: -30,
                    opacity: 0,
                    duration: 0.7,
                    ease: 'expo.out',
                    clearProps: 'transform,opacity',
                },
                0,
            );
            tl.from(
                side.querySelectorAll(
                    '[data-sidebar="header"], [data-sidebar="group-label"], [data-sidebar="menu-item"], [data-sidebar="footer"] > *',
                ),
                {
                    x: -10,
                    opacity: 0,
                    duration: 0.5,
                    ease: 'power3.out',
                    stagger: 0.02,
                    clearProps: 'transform,opacity',
                },
                0.1,
            );
            tl.from(
                side.querySelectorAll('[data-nav-pill]'),
                {
                    scaleX: 0.3,
                    opacity: 0,
                    transformOrigin: 'left center',
                    duration: 0.6,
                    ease: 'back.out(2)',
                    // Not clearProps on transforms: that would also wipe the x/y that
                    // place the pill on the current item.
                },
                0.45,
            );
        }

        tl.from(
            document.querySelectorAll('[data-top-bar] > div > *'),
            {
                y: -12,
                opacity: 0,
                duration: 0.6,
                ease: 'expo.out',
                stagger: 0.05,
                clearProps: 'transform,opacity',
            },
            0.15,
        );
    });

    return () => ctx.revert();
}

/**
 * Let an element lean towards the pointer while it hovers, and spring back when it leaves.
 * Fine pointers only. Returns a function that removes it.
 */
export function magnetic(el: HTMLElement, strength = 0.2): () => void {
    if (reducedMotion() || !finePointer()) {
        return () => {};
    }

    const x = gsap.quickTo(el, 'x', { duration: 0.5, ease: 'power3.out' });
    const y = gsap.quickTo(el, 'y', { duration: 0.5, ease: 'power3.out' });

    const move = (event: PointerEvent) => {
        const box = el.getBoundingClientRect();
        x((event.clientX - (box.left + box.width / 2)) * strength);
        y((event.clientY - (box.top + box.height / 2)) * strength * 1.4);
    };
    const leave = () => {
        x(0);
        y(0);
    };

    el.addEventListener('pointermove', move);
    el.addEventListener('pointerleave', leave);

    return () => {
        el.removeEventListener('pointermove', move);
        el.removeEventListener('pointerleave', leave);
        gsap.set(el, { clearProps: 'transform' });
    };
}

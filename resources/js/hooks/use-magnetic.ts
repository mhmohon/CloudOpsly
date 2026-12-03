import { useCallback } from 'react';
import { magnetic } from '@/lib/motion';

/**
 * A ref that makes an element lean towards the pointer, for a page's main call to action.
 */
export function useMagnetic<T extends HTMLElement>() {
    return useCallback((el: T | null) => (el ? magnetic(el) : undefined), []);
}

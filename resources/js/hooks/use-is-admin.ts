import { usePage } from '@inertiajs/react';

/**
 * Whether the signed-in person is an owner or admin. Users with the "user" role
 * do not see the buttons for actions they may not take; the server refuses them anyway.
 */
export function useIsAdmin(): boolean {
    return usePage().props.auth.isAdmin;
}

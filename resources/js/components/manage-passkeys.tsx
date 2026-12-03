import { router } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { destroy } from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyRegistrationController';
import { EmptyState as KitEmptyState } from '@/components/kit/empty-state';
import { Panel } from '@/components/kit/panel';
import PasskeyItem from '@/components/passkey-item';
import PasskeyRegistration from '@/components/passkey-register';
import type { Passkey } from '@/types/auth';

export type Props = {
    canManagePasskeys?: boolean;
    passkeys?: Passkey[];
};

const EmptyState = () => {
    return (
        <KitEmptyState
            icon={KeyRound}
            title="No passkeys yet"
            className="border-0 bg-transparent py-8 shadow-none"
        >
            Add a passkey to sign in without a password
        </KitEmptyState>
    );
};

export default function ManagePasskeys(props: Props) {
    const passkeys = props.passkeys ?? [];

    const handleDelete = (id: number, onError: () => void) => {
        router.delete(destroy.url(id), {
            preserveScroll: true,
            onError,
        });
    };

    const handleRegisterSuccess = () => {
        router.reload();
    };

    if (!(props.canManagePasskeys ?? false)) {
        return null;
    }

    return (
        <Panel
            title="Passkeys"
            description="Manage your passkeys for passwordless sign-in"
            flush
        >
            {passkeys.length > 0 ? (
                <ul className="row-list border-t px-5">
                    {passkeys.map((passkey) => (
                        <PasskeyItem
                            key={passkey.id}
                            passkey={passkey}
                            onDelete={handleDelete}
                        />
                    ))}
                </ul>
            ) : (
                <div className="border-t">
                    <EmptyState />
                </div>
            )}

            <div className="border-t px-5 py-4">
                <PasskeyRegistration onSuccess={handleRegisterSuccess} />
            </div>
        </Panel>
    );
}

import { KeyRound, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Monogram } from '@/components/kit/monogram';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import type { Passkey } from '@/types/auth';

type Props = {
    passkey: Passkey;
    onDelete: (id: number, onError: () => void) => void;
};

export default function PasskeyItem({ passkey, onDelete }: Props) {
    const [isDeleting, setIsDeleting] = useState(false);

    const handleDelete = () => {
        setIsDeleting(true);
        onDelete(passkey.id, () => setIsDeleting(false));
    };

    return (
        <li>
            <Monogram name={passkey.name} icon={KeyRound} />
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="truncate text-[13.5px] font-semibold">
                        {passkey.name}
                    </p>
                    {passkey.authenticator && (
                        <span className="inline-flex h-5 items-center rounded-[6px] bg-wash px-1.5 text-[11px] font-semibold text-secondary-foreground/80">
                            {passkey.authenticator}
                        </span>
                    )}
                </div>
                <p className="mt-0.5 text-[12.5px] text-muted-foreground">
                    Added {passkey.created_at_diff}
                    {passkey.last_used_at_diff && (
                        <>
                            <span
                                aria-hidden
                                className="mx-1 text-muted-foreground/50"
                            >
                                ·
                            </span>
                            Last used {passkey.last_used_at_diff}
                        </>
                    )}
                </p>
            </div>

            <Dialog>
                <DialogTrigger asChild>
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        className="text-muted-foreground hover:bg-err-tint hover:text-err"
                        aria-label={`Remove ${passkey.name}`}
                    >
                        <Trash2 aria-hidden />
                    </Button>
                </DialogTrigger>
                <DialogContent>
                    <DialogTitle>Remove passkey</DialogTitle>
                    <DialogDescription>
                        Are you sure you want to remove the "{passkey.name}"
                        passkey? You will no longer be able to use it to sign
                        in.
                    </DialogDescription>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline">Cancel</Button>
                        </DialogClose>
                        <Button
                            variant="destructive"
                            onClick={handleDelete}
                            disabled={isDeleting}
                        >
                            {isDeleting ? 'Removing...' : 'Remove passkey'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </li>
    );
}

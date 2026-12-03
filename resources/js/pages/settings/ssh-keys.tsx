import { Form, Head, router } from '@inertiajs/react';
import {
    Check,
    Copy,
    KeyRound,
    Plus,
    RefreshCw,
    Server,
    Trash2,
} from 'lucide-react';
import InputError from '@/components/input-error';
import { EmptyState } from '@/components/kit/empty-state';
import { Monogram } from '@/components/kit/monogram';
import { Panel } from '@/components/kit/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useClipboard } from '@/hooks/use-clipboard';
import { FormFoot } from '@/layouts/settings/layout';
import { destroy, resend, store } from '@/routes/ssh-keys';

type Props = {
    keys: {
        id: number;
        name: string;
        fingerprint: string;
        type: string;
        added: string | null;
    }[];
    servers: { id: number; name: string; logins: string[] }[];
};

const code =
    'rounded-[5px] bg-secondary px-1 py-0.5 font-mono text-[11.5px] text-foreground';

export default function SshKeys({ keys, servers }: Readonly<Props>) {
    const [copied, copy] = useClipboard();

    function remove(key: Props['keys'][number]) {
        if (
            confirm(
                `Remove "${key.name}"? It stops working on every server and site user.`,
            )
        ) {
            router.delete(destroy(key.id).url, { preserveScroll: true });
        }
    }

    return (
        <>
            <Head title="SSH keys" />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <div className="flex min-w-0 flex-col gap-4 xl:col-span-8">
                    <Panel
                        title="SSH keys"
                        description="Log in to your servers without a password. Each key works for the server's login user and for every site user, on every server."
                        flush
                    >
                        {keys.length === 0 ? (
                            <div className="border-t">
                                <EmptyState
                                    icon={KeyRound}
                                    title="No keys yet"
                                    className="border-0 bg-transparent py-10 shadow-none"
                                >
                                    Add the public key from your computer.
                                </EmptyState>
                            </div>
                        ) : (
                            <ul className="row-list border-t px-5">
                                {keys.map((key) => (
                                    <li key={key.id}>
                                        <Monogram
                                            name={key.name}
                                            icon={KeyRound}
                                        />
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-[13.5px] font-semibold">
                                                {key.name}
                                            </p>
                                            <p className="truncate font-mono text-[12px] text-muted-foreground">
                                                {key.type} {key.fingerprint}
                                            </p>
                                        </div>
                                        {key.added && (
                                            <span className="hidden shrink-0 text-[12.5px] text-muted-foreground sm:block">
                                                Added {key.added}
                                            </span>
                                        )}
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="text-muted-foreground hover:bg-err-tint hover:text-err"
                                            onClick={() => remove(key)}
                                            aria-label={`Remove ${key.name}`}
                                        >
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Panel>

                    {keys.length > 0 && servers.length > 0 && (
                        <Panel
                            title="Logging in"
                            description="Log in as a site's user to work on that site with the right file owner. Log in as the server's login user to see everything."
                            action={
                                <Form
                                    {...resend.form()}
                                    options={{ preserveScroll: true }}
                                >
                                    {({ processing }) => (
                                        <Button
                                            type="submit"
                                            variant="outline"
                                            size="sm"
                                            disabled={processing}
                                        >
                                            {processing ? (
                                                <Spinner />
                                            ) : (
                                                <RefreshCw aria-hidden />
                                            )}
                                            Send keys to servers again
                                        </Button>
                                    )}
                                </Form>
                            }
                        >
                            <div className="grid gap-4 md:grid-cols-2">
                                {servers.map((server) => (
                                    <div key={server.id} className="min-w-0">
                                        <p className="mb-2 flex items-center gap-2 text-[13px] font-semibold">
                                            <Server
                                                className="size-3.5 text-muted-foreground"
                                                aria-hidden
                                            />
                                            {server.name}
                                        </p>
                                        <ul className="space-y-1.5">
                                            {server.logins.map((login) => (
                                                <li
                                                    key={login}
                                                    className="flex h-9 items-center gap-2 rounded-[10px] bg-secondary pr-1 pl-3 shadow-[inset_0_0_0_1px_var(--border)]"
                                                >
                                                    <code className="min-w-0 flex-1 truncate font-mono text-[12px]">
                                                        {login}
                                                    </code>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            copy(login)
                                                        }
                                                        className="grid size-7 shrink-0 place-items-center rounded-[8px] text-muted-foreground transition-colors hover:bg-wash hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                        aria-label={`Copy ${login}`}
                                                    >
                                                        {copied === login ? (
                                                            <Check className="size-3.5 text-ok" />
                                                        ) : (
                                                            <Copy className="size-3.5" />
                                                        )}
                                                    </button>
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                ))}
                            </div>
                        </Panel>
                    )}
                </div>

                <Panel
                    title="Add a key"
                    description="Paste a public key: the contents of a .pub file. Never paste a private key."
                    className="xl:col-span-4"
                >
                    <Form
                        {...store.form()}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                    >
                        {({ processing, errors, isDirty }) => (
                            <>
                                <div className="grid gap-4">
                                    <div className="grid gap-2">
                                        <Label htmlFor="name">Name</Label>
                                        <Input
                                            id="name"
                                            name="name"
                                            placeholder="MacBook"
                                            autoComplete="off"
                                        />
                                        <InputError message={errors.name} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="public_key">
                                            Public key
                                        </Label>
                                        <Textarea
                                            id="public_key"
                                            name="public_key"
                                            rows={4}
                                            placeholder="ssh-ed25519 AAAA... you@laptop"
                                            className="font-mono text-xs break-all"
                                            spellCheck={false}
                                        />
                                        <InputError
                                            message={errors.public_key}
                                        />
                                        <p className="text-[12.5px] leading-relaxed text-muted-foreground">
                                            List your keys with{' '}
                                            <code className={code}>
                                                ls ~/.ssh/*.pub
                                            </code>
                                            , then copy one, such as{' '}
                                            <code className={code}>
                                                pbcopy &lt;
                                                ~/.ssh/id_ed25519.pub
                                            </code>{' '}
                                            or{' '}
                                            <code className={code}>
                                                pbcopy &lt; ~/.ssh/id_rsa.pub
                                            </code>
                                            . No key yet? Create one with{' '}
                                            <code className={code}>
                                                ssh-keygen -t ed25519
                                            </code>
                                            .
                                        </p>
                                    </div>
                                </div>
                                <FormFoot
                                    status={
                                        isDirty ? 'Not added yet' : undefined
                                    }
                                >
                                    <Button type="submit" disabled={processing}>
                                        {processing ? <Spinner /> : <Plus />}
                                        Add key
                                    </Button>
                                </FormFoot>
                            </>
                        )}
                    </Form>
                </Panel>
            </div>
        </>
    );
}

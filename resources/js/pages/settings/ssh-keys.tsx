import { Form, Head, router } from '@inertiajs/react';
import { Check, Copy, KeyRound, RefreshCw, Trash2 } from 'lucide-react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useClipboard } from '@/hooks/use-clipboard';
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
            <div className="space-y-10">
                <section className="space-y-4">
                    <Heading
                        variant="small"
                        title="SSH keys"
                        description="Log in to your servers without a password. Each key works for the server's login user and for every site user, on every server."
                    />

                    {keys.length === 0 ? (
                        <p className="rounded-xl border border-dashed p-5 text-sm text-muted-foreground">
                            No keys yet. Add the public key from your computer
                            below.
                        </p>
                    ) : (
                        <ul className="divide-y rounded-xl border bg-card shadow-card">
                            {keys.map((key) => (
                                <li
                                    key={key.id}
                                    className="flex items-center gap-3 p-4"
                                >
                                    <KeyRound
                                        className="size-4 shrink-0 text-muted-foreground"
                                        aria-hidden
                                    />
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium">
                                            {key.name}
                                        </p>
                                        <p className="truncate font-mono text-xs text-muted-foreground">
                                            {key.type} {key.fingerprint}
                                        </p>
                                        {key.added && (
                                            <p className="text-xs text-muted-foreground">
                                                Added {key.added}
                                            </p>
                                        )}
                                    </div>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="text-destructive"
                                        onClick={() => remove(key)}
                                        aria-label={`Remove ${key.name}`}
                                    >
                                        <Trash2 aria-hidden />
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className="space-y-4">
                    <Heading
                        variant="small"
                        title="Add a key"
                        description="Paste a public key: the contents of a .pub file. Never paste a private key."
                    />
                    <Form
                        {...store.form()}
                        options={{ preserveScroll: true }}
                        resetOnSuccess
                        className="space-y-4"
                    >
                        {({ processing, errors }) => (
                            <>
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
                                    <InputError message={errors.public_key} />
                                    <p className="text-sm text-muted-foreground">
                                        List your keys with{' '}
                                        <code className="font-mono text-xs">
                                            ls ~/.ssh/*.pub
                                        </code>
                                        , then copy one, such as{' '}
                                        <code className="font-mono text-xs">
                                            pbcopy &lt; ~/.ssh/id_ed25519.pub
                                        </code>{' '}
                                        or{' '}
                                        <code className="font-mono text-xs">
                                            pbcopy &lt; ~/.ssh/id_rsa.pub
                                        </code>
                                        . No key yet? Create one with{' '}
                                        <code className="font-mono text-xs">
                                            ssh-keygen -t ed25519
                                        </code>
                                        .
                                    </p>
                                </div>
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner />}
                                    Add key
                                </Button>
                            </>
                        )}
                    </Form>
                </section>

                {keys.length > 0 && servers.length > 0 && (
                    <section className="space-y-4">
                        <Heading
                            variant="small"
                            title="Logging in"
                            description="Log in as a site's user to work on that site with the right file owner. Log in as the server's login user to see everything."
                        />
                        <div className="space-y-4">
                            {servers.map((server) => (
                                <div key={server.id} className="space-y-1.5">
                                    <p className="text-sm font-medium">
                                        {server.name}
                                    </p>
                                    <ul className="space-y-1">
                                        {server.logins.map((login) => (
                                            <li
                                                key={login}
                                                className="flex items-center gap-2 rounded-md bg-muted px-3 py-1.5"
                                            >
                                                <code className="min-w-0 flex-1 truncate font-mono text-xs">
                                                    {login}
                                                </code>
                                                <button
                                                    type="button"
                                                    onClick={() => copy(login)}
                                                    className="shrink-0 text-muted-foreground hover:text-foreground"
                                                    aria-label={`Copy ${login}`}
                                                >
                                                    {copied === login ? (
                                                        <Check className="size-3.5" />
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
                                    <RefreshCw aria-hidden />
                                    Send keys to servers again
                                </Button>
                            )}
                        </Form>
                    </section>
                )}
            </div>
        </>
    );
}

import { Head, router, useForm } from '@inertiajs/react';
import { Check, ExternalLink, Unplug } from 'lucide-react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Panel } from '@/components/kit/panel';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { FormFoot } from '@/layouts/settings/layout';
import { destroy, edit, update } from '@/routes/dns';

type Props = { cloudflare: boolean; tokenUrl: string };

export default function DnsSettings({ cloudflare, tokenUrl }: Readonly<Props>) {
    const form = useForm({ cloudflare_token: '' });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(update().url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    return (
        <>
            <Head title="DNS" />
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="Cloudflare"
                    description="With a Cloudflare API token, Update DNS on a site sets its A records for you, and shows where a proxied domain really goes."
                    className="xl:col-span-8"
                    action={
                        cloudflare ? (
                            <Tag tone="ok">Connected</Tag>
                        ) : (
                            <Tag tone="muted">Not connected</Tag>
                        )
                    }
                >
                    <form onSubmit={submit}>
                        <div className="grid gap-2">
                            <Label htmlFor="cloudflare_token">API token</Label>
                            <Input
                                id="cloudflare_token"
                                type="password"
                                value={form.data.cloudflare_token}
                                onChange={(e) =>
                                    form.setData(
                                        'cloudflare_token',
                                        e.target.value.trim(),
                                    )
                                }
                                placeholder={
                                    cloudflare
                                        ? 'Saved. Paste a new token to replace it.'
                                        : 'Paste the token'
                                }
                                autoComplete="off"
                                spellCheck={false}
                                className="font-mono"
                            />
                            <InputError
                                message={form.errors.cloudflare_token}
                            />
                        </div>

                        <FormFoot
                            status={
                                form.processing
                                    ? 'Checking the token with Cloudflare…'
                                    : 'The token is checked before it is saved, and stored encrypted.'
                            }
                        >
                            {cloudflare && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() =>
                                        router.delete(destroy().url, {
                                            preserveScroll: true,
                                        })
                                    }
                                >
                                    <Unplug />
                                    Disconnect
                                </Button>
                            )}
                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    form.data.cloudflare_token === ''
                                }
                            >
                                {form.processing ? <Spinner /> : <Check />}
                                {cloudflare ? 'Replace token' : 'Connect'}
                            </Button>
                        </FormFoot>
                    </form>
                </Panel>

                <Panel
                    title="Make a token"
                    description="It only needs to edit DNS, nothing else on the account"
                    className="xl:col-span-4"
                >
                    <ol className="list-decimal space-y-2 pl-4 text-[13px] text-secondary-foreground">
                        <li>
                            In Cloudflare, open My Profile → API Tokens → Create
                            Token.
                        </li>
                        <li>
                            Use the <b>Edit zone DNS</b> template.
                        </li>
                        <li>
                            Under Zone Resources, pick the domains the panel may
                            change, or All zones.
                        </li>
                        <li>Create it, copy the token and paste it here.</li>
                    </ol>
                    <Button
                        type="button"
                        variant="outline"
                        className="mt-4"
                        asChild
                    >
                        <a href={tokenUrl} target="_blank" rel="noreferrer">
                            <ExternalLink />
                            Open API Tokens
                        </a>
                    </Button>
                </Panel>
            </div>
        </>
    );
}

DnsSettings.layout = {
    breadcrumbs: [{ title: 'DNS', href: edit() }],
};

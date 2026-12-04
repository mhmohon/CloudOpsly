import { Link, router } from '@inertiajs/react';
import {
    Bot,
    Check,
    Copy,
    MessageSquarePlus,
    Plus,
    Send,
    Trash2,
} from 'lucide-react';
import type { FormEvent, KeyboardEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { Segmented } from '@/components/kit/segmented';
import { Tag } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useClipboard } from '@/hooks/use-clipboard';
import { timeAgo } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    conversation as newConversation,
    destroy,
    prompt as sendPrompt,
    store,
    token as gatewayToken,
} from '@/routes/servers/agents';
import { show as showTask } from '@/routes/tasks';
import type {
    AgentMessage,
    AgentOffer,
    InstalledAgent,
    ServerAgents as Agents,
    ServerDetail,
} from '@/types';

/**
 * AI agents on a server: install one with a click and an API key, then talk to it here.
 * Each message runs as a task, so the conversation is also in the server's activity.
 */
export function ServerAgents({
    server,
    agents,
}: Readonly<{ server: ServerDetail; agents: Agents }>) {
    const active = agents.installed.filter(
        (agent) => agent.status === 'active',
    );
    const [chosen, setChosen] = useState<number | null>(null);
    const chatting =
        active.find((agent) => agent.id === chosen) ?? active[0] ?? null;

    return (
        <>
            {agents.catalog.map((offer) => (
                <AgentCard
                    key={offer.kind}
                    server={server}
                    offer={offer}
                    agent={
                        agents.installed.find(
                            (agent) => agent.kind === offer.kind,
                        ) ?? null
                    }
                    chatting={chatting?.kind === offer.kind}
                    onChat={(id) => setChosen(id)}
                    className="xl:col-span-4"
                />
            ))}

            {chatting && (
                <Chat
                    key={chatting.id}
                    server={server}
                    agent={chatting}
                    ssh={agents.ssh}
                    className="xl:col-span-12"
                />
            )}
        </>
    );
}

/* One agent: what it is, and installing or removing it ------------------- */

function AgentCard({
    server,
    offer,
    agent,
    chatting,
    onChat,
    className,
}: Readonly<{
    server: ServerDetail;
    offer: AgentOffer;
    agent: InstalledAgent | null;
    chatting: boolean;
    onChat: (id: number) => void;
    className?: string;
}>) {
    const [installing, setInstalling] = useState(false);
    const [removing, setRemoving] = useState(false);

    return (
        <Panel
            title={
                <>
                    <Bot className="size-4 text-muted-foreground" aria-hidden />
                    {offer.label}
                </>
            }
            action={agent && <AgentStatus agent={agent} />}
            className={cn('flex flex-col', className)}
            bodyClassName="flex-1"
        >
            <p className="text-[13px] text-muted-foreground">
                {offer.description}
            </p>

            {agent && (
                <dl className="mt-3 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-[12.5px]">
                    <dt className="text-muted-foreground">Key</dt>
                    <dd>{agent.provider}</dd>
                    <dt className="text-muted-foreground">Runs as</dt>
                    <dd className="font-mono">
                        {agent.user}
                        {agent.sudo && (
                            <span className="ml-2 font-sans">
                                <Tag tone="warn">sudo</Tag>
                            </span>
                        )}
                    </dd>
                    {agent.version && (
                        <>
                            <dt className="text-muted-foreground">Version</dt>
                            <dd className="font-mono">{agent.version}</dd>
                        </>
                    )}
                </dl>
            )}

            <div className="mt-4 flex flex-wrap items-center gap-2">
                {agent === null && (
                    <Button size="sm" onClick={() => setInstalling(true)}>
                        <Plus aria-hidden />
                        Install
                    </Button>
                )}
                {agent?.status === 'active' && (
                    <Button
                        size="sm"
                        variant={chatting ? 'secondary' : 'outline'}
                        onClick={() => onChat(agent.id)}
                        aria-pressed={chatting}
                    >
                        <Send aria-hidden />
                        {chatting ? 'Chatting' : 'Chat'}
                    </Button>
                )}
                {agent?.status === 'failed' && (
                    <Button size="sm" onClick={() => setInstalling(true)}>
                        Install again
                    </Button>
                )}
                {agent?.task_id &&
                    (agent.status !== 'active' || agent.version === null) && (
                        <Button size="sm" variant="ghost" asChild>
                            <Link href={showTask(agent.task_id)}>View log</Link>
                        </Button>
                    )}
                {agent &&
                    (agent.status === 'active' ||
                        agent.status === 'failed') && (
                        <Button
                            size="sm"
                            variant="ghost"
                            className="ml-auto text-err hover:text-err"
                            onClick={() => setRemoving(true)}
                            aria-label={`Remove ${offer.label}`}
                        >
                            <Trash2 aria-hidden />
                            Remove
                        </Button>
                    )}
            </div>

            <InstallDialog
                server={server}
                offer={offer}
                open={installing}
                onClose={() => setInstalling(false)}
            />
            {agent && (
                <RemoveDialog
                    server={server}
                    agent={agent}
                    open={removing}
                    onClose={() => setRemoving(false)}
                />
            )}
        </Panel>
    );
}

function AgentStatus({ agent }: Readonly<{ agent: InstalledAgent }>) {
    switch (agent.status) {
        case 'installing':
            return (
                <Tag tone="info" busy>
                    Installing
                </Tag>
            );
        case 'removing':
            return (
                <Tag tone="info" busy>
                    Removing
                </Tag>
            );
        case 'failed':
            return <Tag tone="bad">Failed</Tag>;
        default:
            return <Tag tone="ok">Ready</Tag>;
    }
}

function InstallDialog({
    server,
    offer,
    open,
    onClose,
}: Readonly<{
    server: ServerDetail;
    offer: AgentOffer;
    open: boolean;
    onClose: () => void;
}>) {
    const [provider, setProvider] = useState(offer.providers[0].value);
    const [apiKey, setApiKey] = useState('');
    const [sudo, setSudo] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState(false);
    const providerLabel =
        offer.providers.find((option) => option.value === provider)?.label ??
        provider;

    function submit(event: FormEvent) {
        event.preventDefault();
        setSending(true);
        router.post(
            store(server.id).url,
            { kind: offer.kind, provider, api_key: apiKey.trim(), sudo },
            {
                preserveScroll: true,
                onError: setErrors,
                onSuccess: () => {
                    setApiKey('');
                    setErrors({});
                    onClose();
                },
                onFinish: () => setSending(false),
            },
        );
    }

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-5">
                    <DialogHeader>
                        <DialogTitle>Install {offer.label}</DialogTitle>
                        <DialogDescription>
                            It runs as its own Linux user on {server.name}, with
                            a Node.js of its own. Your key is stored encrypted
                            in the panel and on the server, where only that user
                            can read it.
                        </DialogDescription>
                    </DialogHeader>

                    {offer.providers.length > 1 && (
                        <div className="grid gap-2">
                            <Label>Model provider</Label>
                            <Segmented
                                options={offer.providers.map(
                                    (option) =>
                                        [option.value, option.label] as const,
                                )}
                                value={provider}
                                onChange={setProvider}
                                label="Model provider"
                            />
                        </div>
                    )}

                    <div className="grid gap-2">
                        <Label htmlFor={`api-key-${offer.kind}`}>
                            {providerLabel} API key
                        </Label>
                        <Input
                            id={`api-key-${offer.kind}`}
                            type="password"
                            autoComplete="off"
                            spellCheck={false}
                            value={apiKey}
                            onChange={(event) => setApiKey(event.target.value)}
                            placeholder={
                                provider === 'anthropic' ? 'sk-ant-…' : 'sk-…'
                            }
                            required
                        />
                        <InputError message={errors.api_key ?? errors.kind} />
                    </div>

                    <div className="flex items-start gap-3">
                        <Checkbox
                            id={`sudo-${offer.kind}`}
                            checked={sudo}
                            onCheckedChange={(checked) =>
                                setSudo(checked === true)
                            }
                        />
                        <div className="grid gap-1">
                            <Label htmlFor={`sudo-${offer.kind}`}>
                                Let it run commands as root
                            </Label>
                            <p className="text-[12.5px] text-muted-foreground">
                                With sudo it can install packages, restart
                                services and change any site. Without it, it
                                works only in its own folder.
                            </p>
                        </div>
                    </div>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={sending || !apiKey}>
                            {sending && <Spinner />}
                            Install {offer.label}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RemoveDialog({
    server,
    agent,
    open,
    onClose,
}: Readonly<{
    server: ServerDetail;
    agent: InstalledAgent;
    open: boolean;
    onClose: () => void;
}>) {
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);

    function remove() {
        setSending(true);
        router.delete(destroy([server.id, agent.id]).url, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors)[0] ?? null),
            onSuccess: onClose,
            onFinish: () => setSending(false),
        });
    }

    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Remove {agent.label}?</DialogTitle>
                    <DialogDescription>
                        Its user {agent.user} is deleted with everything in its
                        home folder: its key, settings, memory and workspace.
                        {agent.kind === 'openclaw' &&
                            ' The gateway service is stopped and removed.'}
                    </DialogDescription>
                </DialogHeader>
                <InputError message={error ?? undefined} />
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline">Cancel</Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        disabled={sending}
                        onClick={remove}
                    >
                        {sending && <Spinner />}
                        Remove {agent.label}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/* Talking to an agent ----------------------------------------------------- */

function Chat({
    server,
    agent,
    ssh,
    className,
}: Readonly<{
    server: ServerDetail;
    agent: InstalledAgent;
    ssh: Agents['ssh'];
    className?: string;
}>) {
    const [text, setText] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const list = useRef<HTMLDivElement>(null);
    const waiting = agent.messages.some(
        (message) =>
            message.status === 'pending' || message.status === 'running',
    );
    const last = agent.messages.at(-1);

    // Follow the conversation as messages and answers arrive.
    useEffect(() => {
        list.current?.scrollTo({ top: list.current.scrollHeight });
    }, [agent.messages.length, last?.status]);

    function send(event?: FormEvent) {
        event?.preventDefault();

        if (!text.trim() || waiting || sending) {
            return;
        }

        setError(null);
        setSending(true);
        router.post(
            sendPrompt([server.id, agent.id]).url,
            { prompt: text },
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(errors.prompt ?? Object.values(errors)[0] ?? null),
                onSuccess: () => setText(''),
                onFinish: () => setSending(false),
            },
        );
    }

    function onKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
        // Enter sends; Shift+Enter starts a new line.
        if (
            event.key === 'Enter' &&
            !event.shiftKey &&
            !event.nativeEvent.isComposing
        ) {
            send();
        }
    }

    function startOver() {
        setError(null);
        router.post(
            newConversation([server.id, agent.id]).url,
            {},
            {
                preserveScroll: true,
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
            },
        );
    }

    return (
        <Panel
            title={`Chat with ${agent.label}`}
            description={`Runs on ${server.name} as ${agent.user}, in /home/${agent.user}/workspace. It remembers this conversation until you start a new one.`}
            action={
                agent.messages.length > 0 && (
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={startOver}
                        disabled={waiting}
                    >
                        <MessageSquarePlus aria-hidden />
                        New conversation
                    </Button>
                )
            }
            className={className}
            flush
        >
            <div
                ref={list}
                className="max-h-[560px] min-h-40 overflow-y-auto border-t px-5 py-4"
                aria-live="polite"
            >
                {agent.messages.length === 0 ? (
                    <p className="py-8 text-center text-[13px] text-muted-foreground">
                        Ask {agent.label} something, such as “Why is the disk
                        filling up?” or “Set up a cron job that clears /tmp
                        every night.”
                    </p>
                ) : (
                    <ol className="grid gap-5">
                        {agent.messages.map((message) => (
                            <Message
                                key={message.id}
                                message={message}
                                agent={agent}
                            />
                        ))}
                    </ol>
                )}
            </div>

            <form onSubmit={send} className="border-t px-5 py-4">
                <Textarea
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    onKeyDown={onKeyDown}
                    placeholder={
                        waiting
                            ? `${agent.label} is working on your last message…`
                            : `Message ${agent.label}`
                    }
                    aria-label={`Message ${agent.label}`}
                    maxLength={8000}
                    className="min-h-20"
                />
                <div className="mt-2 flex items-center justify-between gap-3">
                    <span className="text-[12px] text-muted-foreground">
                        {error ? (
                            <span role="alert" className="text-err">
                                {error}
                            </span>
                        ) : (
                            'Enter to send, Shift+Enter for a new line.'
                        )}
                    </span>
                    <Button
                        type="submit"
                        size="sm"
                        disabled={!text.trim() || waiting || sending}
                    >
                        {sending || waiting ? (
                            <Spinner />
                        ) : (
                            <Send aria-hidden />
                        )}
                        Send
                    </Button>
                </div>
            </form>

            {agent.gateway_port !== null && (
                <WebChat server={server} agent={agent} ssh={ssh} />
            )}
        </Panel>
    );
}

function Message({
    message,
    agent,
}: Readonly<{ message: AgentMessage; agent: InstalledAgent }>) {
    const busy = message.status === 'pending' || message.status === 'running';

    return (
        <li className="grid gap-2">
            <div className="ml-auto max-w-[85%] rounded-xl bg-wash px-3.5 py-2.5">
                <p className="text-[13.5px] whitespace-pre-wrap">
                    {message.prompt}
                </p>
                <p className="mt-1 text-right text-[11px] text-muted-foreground">
                    {message.user ?? 'Someone'}
                    {message.created_at && ` · ${timeAgo(message.created_at)}`}
                </p>
            </div>
            <div className="max-w-[92%]">
                <p className="mb-1 flex items-center gap-2 text-[11.5px] font-semibold text-muted-foreground">
                    <Bot className="size-3.5" aria-hidden />
                    {agent.label}
                    {busy && (
                        <Tag tone="info" busy>
                            {message.status === 'pending'
                                ? 'Waiting'
                                : 'Working'}
                        </Tag>
                    )}
                    {message.status === 'failed' && (
                        <Tag tone="bad">Failed</Tag>
                    )}
                </p>
                {message.reply ? (
                    <pre className="overflow-x-auto rounded-xl border bg-card px-3.5 py-2.5 font-sans text-[13.5px] leading-relaxed whitespace-pre-wrap">
                        {message.reply}
                    </pre>
                ) : (
                    busy && (
                        <p className="text-[13px] text-muted-foreground">
                            Thinking…
                        </p>
                    )
                )}
                {message.error && (
                    <p className="mt-1 text-[12px] text-err">
                        {message.error}{' '}
                        <Link
                            href={showTask(message.id)}
                            className="underline underline-offset-2"
                        >
                            Full log
                        </Link>
                    </p>
                )}
            </div>
        </li>
    );
}

/** OpenClaw's own web chat, reached through an SSH tunnel to its gateway. */
function WebChat({
    server,
    agent,
    ssh,
}: Readonly<{
    server: ServerDetail;
    agent: InstalledAgent;
    ssh: Agents['ssh'];
}>) {
    const [copied, copy] = useClipboard();
    const [secret, setSecret] = useState<string | null>(null);
    const port = agent.gateway_port ?? 18789;
    const tunnel = `ssh -N -L ${port}:127.0.0.1:${port}${ssh.port !== 22 ? ` -p ${ssh.port}` : ''} ${ssh.user}@${ssh.host}`;

    async function reveal() {
        const response = await fetch(gatewayToken([server.id, agent.id]).url, {
            headers: { Accept: 'application/json' },
        });
        setSecret(((await response.json()) as { token: string }).token);
    }

    return (
        <PanelFoot>
            <div className="grid w-full gap-2 py-1">
                <p className="text-[12.5px]">
                    <span className="font-semibold">OpenClaw web chat.</span>{' '}
                    The gateway listens only on the server itself. Open a tunnel
                    with your own SSH login, then go to{' '}
                    <a
                        href={`http://localhost:${port}/`}
                        target="_blank"
                        rel="noreferrer"
                        className="font-mono underline underline-offset-2"
                    >
                        http://localhost:{port}
                    </a>{' '}
                    and paste the gateway secret.
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <code className="rounded-md bg-wash px-2 py-1 font-mono text-[12px] break-all">
                        {tunnel}
                    </code>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => copy(tunnel)}
                        aria-label="Copy the tunnel command"
                    >
                        {copied === tunnel ? (
                            <Check aria-hidden />
                        ) : (
                            <Copy aria-hidden />
                        )}
                    </Button>
                    {secret ? (
                        <>
                            <code className="rounded-md bg-wash px-2 py-1 font-mono text-[12px] break-all">
                                {secret}
                            </code>
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => copy(secret)}
                                aria-label="Copy the gateway secret"
                            >
                                {copied === secret ? (
                                    <Check aria-hidden />
                                ) : (
                                    <Copy aria-hidden />
                                )}
                            </Button>
                        </>
                    ) : (
                        <Button variant="outline" size="sm" onClick={reveal}>
                            Show gateway secret
                        </Button>
                    )}
                </div>
            </div>
        </PanelFoot>
    );
}

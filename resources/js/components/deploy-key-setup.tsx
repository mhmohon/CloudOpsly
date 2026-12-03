import {
    Check,
    Copy,
    ExternalLink,
    KeyRound,
    RefreshCw,
    ShieldCheck,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { requestJson } from '@/lib/json';
import { check, store } from '@/routes/sites/deploy-keys';

type Issued = { id: string; public_key: string; add_url: string };

export type DeployKeyAccess = {
    keyId: string;
    branches: string[];
    defaultBranch: string | null;
};

/**
 * For a private repository the GitHub App cannot read: the panel makes a deploy key, the
 * repository's owner adds it on GitHub, and the panel checks from the server that GitHub
 * accepts it. Nothing else on their GitHub account is shared with the panel.
 */
export function DeployKeySetup({
    repository,
    serverId,
    onReady,
    onCancel,
}: Readonly<{
    repository: string;
    serverId: number;
    onReady: (access: DeployKeyAccess) => void;
    onCancel: () => void;
}>) {
    const [issued, setIssued] = useState<Issued | null>(null);
    const [checking, setChecking] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [copied, copy] = useClipboard();

    async function makeKey() {
        setError(null);
        setIssued(null);

        try {
            setIssued(
                await requestJson<Issued>(store().url, {
                    method: 'POST',
                    body: JSON.stringify({ repository }),
                }),
            );
        } catch (e) {
            setError(e instanceof Error ? e.message : 'No key was made.');
        }
    }

    useEffect(() => {
        void makeKey();
        // A new key for each repository tried.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [repository]);

    async function checkAccess() {
        if (!issued) {
            return;
        }

        setChecking(true);
        setError(null);

        try {
            const result = await requestJson<{
                branches: string[];
                default_branch: string | null;
            }>(check(issued.id).url, {
                method: 'POST',
                body: JSON.stringify({ repository, server_id: serverId }),
            });
            onReady({
                keyId: issued.id,
                branches: result.branches,
                defaultBranch: result.default_branch,
            });
        } catch (e) {
            setError(e instanceof Error ? e.message : 'The check failed.');
        } finally {
            setChecking(false);
        }
    }

    return (
        <section className="space-y-4 rounded-[14px] bg-card p-5 shadow-[inset_0_0_0_1px_var(--border)]">
            <div className="flex items-start gap-3">
                <span className="grid size-9 shrink-0 place-items-center rounded-[10px] bg-lime-soft text-lime-text">
                    <KeyRound className="size-4" aria-hidden />
                </span>
                <div className="min-w-0">
                    <h3 className="text-[14px] font-semibold">
                        Deploy {repository} with a deploy key
                    </h3>
                    <p className="text-[13px] text-muted-foreground">
                        For a private repository the GitHub App can&rsquo;t
                        read, such as one on someone else&rsquo;s account. The
                        key can only read this one repository.
                    </p>
                </div>
            </div>

            <ol className="space-y-3 text-[13px]">
                <li className="space-y-2">
                    <p>
                        <span className="font-semibold">1.</span> Copy the key.
                    </p>
                    {issued ? (
                        <div className="flex gap-2">
                            <Input
                                readOnly
                                aria-label="Deploy key"
                                value={issued.public_key}
                                className="font-mono text-xs"
                                onFocus={(e) => e.target.select()}
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => copy(issued.public_key)}
                            >
                                {copied === issued.public_key ? (
                                    <Check />
                                ) : (
                                    <Copy />
                                )}
                                Copy
                            </Button>
                        </div>
                    ) : (
                        !error && (
                            <p className="flex items-center gap-2 text-muted-foreground">
                                <Spinner /> Making a key…
                            </p>
                        )
                    )}
                </li>
                <li className="space-y-2">
                    <p>
                        <span className="font-semibold">2.</span> On GitHub, add
                        it under the repository&rsquo;s{' '}
                        <span className="font-semibold">
                            Settings → Deploy keys
                        </span>
                        . Leave &ldquo;Allow write access&rdquo; off. Whoever
                        owns the repository can do this.
                    </p>
                    {issued && (
                        <Button type="button" variant="outline" asChild>
                            <a
                                href={issued.add_url}
                                target="_blank"
                                rel="noreferrer"
                            >
                                <ExternalLink />
                                Open Deploy keys on GitHub
                            </a>
                        </Button>
                    )}
                </li>
                <li className="space-y-2">
                    <p>
                        <span className="font-semibold">3.</span> Check that the
                        server can read the repository.
                    </p>
                </li>
            </ol>

            {error && (
                <p
                    className="rounded-[11px] bg-err-tint px-3.5 py-2.5 text-[13px] text-err"
                    role="alert"
                >
                    {error}
                </p>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    onClick={checkAccess}
                    disabled={!issued || checking}
                >
                    {checking ? <Spinner /> : <ShieldCheck />}
                    Check access
                </Button>
                {error && !issued && (
                    <Button type="button" variant="outline" onClick={makeKey}>
                        <RefreshCw />
                        Make a key
                    </Button>
                )}
                <Button type="button" variant="ghost" onClick={onCancel}>
                    Cancel
                </Button>
            </div>
        </section>
    );
}

import { router, useForm } from '@inertiajs/react';
import { Download, PackageCheck, ShieldCheck } from 'lucide-react';
import type { FormEvent } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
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
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { requestJson } from '@/lib/json';
import { automatic, install, packages } from '@/routes/servers/updates';
import type { ServerDetail, UpgradablePackage } from '@/types';

/**
 * Operating system updates: what is waiting, installing it now, and how the server
 * installs security updates by itself.
 */
export function ServerUpdates({
    server,
    busy,
}: Readonly<{ server: ServerDetail; busy: boolean }>) {
    const isAdmin = useIsAdmin();
    const stats = server.stats;
    const [list, setList] = useState<UpgradablePackage[] | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [installing, setInstalling] = useState<'security' | 'all' | null>(
        null,
    );

    const total = stats?.updates ?? null;
    const security = stats?.security_updates ?? null;

    function loadList() {
        setLoading(true);
        setError(null);
        requestJson<{ packages: UpgradablePackage[] }>(packages(server.id).url)
            .then((body) => setList(body.packages))
            .catch((e: Error) => setError(e.message))
            .finally(() => setLoading(false));
    }

    function run(mode: 'security' | 'all') {
        setInstalling(mode);
        router.post(
            install(server.id).url,
            { mode },
            {
                preserveScroll: true,
                onError: (errors) => setError(errors.mode ?? null),
                onSuccess: () => setList(null),
                onFinish: () => setInstalling(null),
            },
        );
    }

    return (
        <section className="rounded-xl border bg-card p-5 shadow-card">
            <div className="mb-4 flex min-h-8 items-center justify-between gap-3">
                <h2 className="font-medium">Updates</h2>
                {isAdmin && <AutomaticUpdates server={server} busy={busy} />}
            </div>

            <div className="space-y-4 text-sm">
                <p>
                    {total === null
                        ? 'Not known yet. Refresh the server details to count them.'
                        : total === 0
                          ? 'Everything is up to date.'
                          : `${total} ${total === 1 ? 'update is' : 'updates are'} waiting${security ? `, ${security} of them for security` : ''}.`}
                </p>

                <p className="text-muted-foreground">
                    {server.update_settings.enabled
                        ? `Security updates install by themselves every day.${server.update_settings.reboot ? ` When one needs it, the server restarts at ${server.update_settings.reboot_time}.` : ' Restarts are left to you.'}`
                        : 'Automatic updates are off. Install them from here.'}
                </p>

                {isAdmin && (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            size="sm"
                            onClick={() => run('security')}
                            disabled={busy || installing !== null}
                        >
                            {installing === 'security' ? (
                                <Spinner />
                            ) : (
                                <ShieldCheck aria-hidden />
                            )}
                            Install security updates
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => run('all')}
                            disabled={busy || installing !== null}
                        >
                            {installing === 'all' ? (
                                <Spinner />
                            ) : (
                                <Download aria-hidden />
                            )}
                            Install all updates
                        </Button>
                    </div>
                )}
                {isAdmin && busy && (
                    <p className="text-xs text-muted-foreground">
                        Updates can be installed once the running task has
                        finished: they restart services a deploy may be using.
                    </p>
                )}

                {error && (
                    <p className="text-red-600 dark:text-red-400">{error}</p>
                )}

                {list === null ? (
                    <Button
                        variant="link"
                        size="sm"
                        className="h-auto px-0"
                        onClick={loadList}
                        disabled={loading}
                    >
                        {loading && <Spinner />}
                        See which packages
                    </Button>
                ) : list.length === 0 ? (
                    <p className="flex items-center gap-2 text-muted-foreground">
                        <PackageCheck className="size-4" aria-hidden />
                        No packages waiting, as of the server's last check.
                    </p>
                ) : (
                    <ul className="max-h-64 divide-y overflow-auto rounded-lg border">
                        {list.map((pkg) => (
                            <li
                                key={pkg.name}
                                className="flex items-center justify-between gap-3 px-3 py-1.5"
                            >
                                <span className="flex min-w-0 items-center gap-2">
                                    <span className="truncate font-mono text-xs">
                                        {pkg.name}
                                    </span>
                                    {pkg.security && (
                                        <span className="rounded bg-amber-500/15 px-1.5 py-0.5 text-[11px] text-amber-800 dark:text-amber-300">
                                            security
                                        </span>
                                    )}
                                </span>
                                <span
                                    className="shrink-0 truncate font-mono text-[11px] text-muted-foreground"
                                    title={`${pkg.from} → ${pkg.to}`}
                                >
                                    {pkg.to}
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </section>
    );
}

function AutomaticUpdates({
    server,
    busy,
}: Readonly<{ server: ServerDetail; busy: boolean }>) {
    const [open, setOpen] = useState(false);
    const current = server.update_settings;
    const form = useForm({
        enabled: current.enabled,
        reboot: current.reboot,
        reboot_time: current.reboot_time,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(automatic(server.id).url, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    }

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                form.setData({
                    enabled: current.enabled,
                    reboot: current.reboot,
                    reboot_time: current.reboot_time,
                });
                form.clearErrors();
            }}
        >
            <DialogTrigger asChild>
                <Button variant="ghost" size="sm" disabled={busy}>
                    Automatic updates
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader>
                        <DialogTitle>Automatic updates</DialogTitle>
                        <DialogDescription>
                            Ubuntu's unattended-upgrades installs security
                            updates once a day. Other updates are left for you
                            to install from here.
                        </DialogDescription>
                    </DialogHeader>

                    <label className="flex items-start gap-3 text-sm">
                        <Checkbox
                            checked={form.data.enabled}
                            onCheckedChange={(checked) =>
                                form.setData('enabled', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span>
                            <span className="font-medium">
                                Install security updates every day
                            </span>
                            <span className="block text-muted-foreground">
                                Recommended. Turning this off leaves known
                                security holes open until someone installs the
                                updates.
                            </span>
                        </span>
                    </label>

                    <label className="flex items-start gap-3 text-sm">
                        <Checkbox
                            checked={form.data.enabled && form.data.reboot}
                            disabled={!form.data.enabled}
                            onCheckedChange={(checked) =>
                                form.setData('reboot', checked === true)
                            }
                            className="mt-0.5"
                        />
                        <span>
                            <span className="font-medium">
                                Restart by itself when an update needs it
                            </span>
                            <span className="block text-muted-foreground">
                                New kernels only take effect after a restart.
                                Sites are offline for a minute or two while it
                                restarts.
                            </span>
                        </span>
                    </label>

                    {form.data.enabled && form.data.reboot && (
                        <div className="grid gap-2 pl-7">
                            <Label htmlFor="reboot_time">
                                Restart at (server time)
                            </Label>
                            <Input
                                id="reboot_time"
                                type="time"
                                value={form.data.reboot_time}
                                onChange={(e) =>
                                    form.setData('reboot_time', e.target.value)
                                }
                                className="w-32"
                                required
                            />
                            <InputError message={form.errors.reboot_time} />
                        </div>
                    )}

                    <InputError message={form.errors.enabled} />

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            Save on the server
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

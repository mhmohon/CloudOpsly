import { Form, Head, router } from '@inertiajs/react';
import { Check, Copy, Mail, RefreshCw, Trash2, X } from 'lucide-react';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { invite } from '@/routes/team';
import {
    resend as resendInvitation,
    revoke as revokeInvitation,
} from '@/routes/team/invitations';
import {
    remove as removeMember,
    role as changeRole,
} from '@/routes/team/members';
import type { UserRole } from '@/types';

type Member = {
    id: number;
    name: string;
    email: string;
    role: UserRole;
    is_me: boolean;
    joined: string | null;
};

type Invitation = {
    id: number;
    email: string;
    role: UserRole;
    invited_by: string | null;
    expired: boolean;
    expires: string;
};

type Props = {
    members: Member[];
    invitations: Invitation[];
    inviteLink: { email: string; url: string } | null;
};

const ROLE_HELP: Record<UserRole, string> = {
    owner: 'Set the panel up. Can do everything.',
    admin: 'Can do everything, including adding, removing and wiping servers, and managing the team.',
    user: 'Uses the servers and sites: deploys, commands, logs, environment and databases. Cannot add, remove, wipe or restart servers, delete sites or databases, or change settings.',
};

const ROLE_LABEL: Record<UserRole, string> = {
    owner: 'Owner',
    admin: 'Admin',
    user: 'User',
};

export default function Team({
    members,
    invitations,
    inviteLink,
}: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const [copied, copy] = useClipboard();

    function remove(member: Member) {
        if (
            confirm(
                `Remove ${member.name}? They can no longer log in. Their past deploys stay in the activity log.`,
            )
        ) {
            router.delete(removeMember(member.id).url, {
                preserveScroll: true,
            });
        }
    }

    function revoke(invitation: Invitation) {
        if (confirm(`Cancel the invitation for ${invitation.email}?`)) {
            router.delete(revokeInvitation(invitation.id).url, {
                preserveScroll: true,
            });
        }
    }

    return (
        <>
            <Head title="Team" />
            <div className="space-y-10">
                <section className="space-y-4">
                    <Heading
                        variant="small"
                        title="Team"
                        description="Everyone here shares this panel's servers and sites."
                    />

                    <ul className="divide-y rounded-xl border bg-card shadow-card">
                        {members.map((member) => (
                            <li
                                key={member.id}
                                className="flex flex-wrap items-center gap-3 p-4"
                            >
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">
                                        {member.name}
                                        {member.is_me && (
                                            <span className="font-normal text-muted-foreground">
                                                {' '}
                                                (you)
                                            </span>
                                        )}
                                    </p>
                                    <p className="truncate text-sm text-muted-foreground">
                                        {member.email}
                                    </p>
                                </div>
                                {isAdmin &&
                                member.role !== 'owner' &&
                                !member.is_me ? (
                                    <>
                                        <NativeSelect
                                            aria-label={`Role of ${member.name}`}
                                            className="w-28"
                                            value={member.role}
                                            onChange={(e) =>
                                                router.put(
                                                    changeRole(member.id).url,
                                                    { role: e.target.value },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <option value="admin">Admin</option>
                                            <option value="user">User</option>
                                        </NativeSelect>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Remove ${member.name}`}
                                            onClick={() => remove(member)}
                                        >
                                            <Trash2 />
                                        </Button>
                                    </>
                                ) : (
                                    <Badge variant="secondary">
                                        {ROLE_LABEL[member.role]}
                                    </Badge>
                                )}
                            </li>
                        ))}
                    </ul>

                    <dl className="grid gap-2 text-sm text-muted-foreground">
                        {(['admin', 'user'] as const).map((role) => (
                            <div key={role}>
                                <dt className="inline font-medium text-foreground">
                                    {ROLE_LABEL[role]}:
                                </dt>{' '}
                                <dd className="inline">{ROLE_HELP[role]}</dd>
                            </div>
                        ))}
                    </dl>
                </section>

                {isAdmin && (
                    <section className="space-y-4">
                        <Heading
                            variant="small"
                            title="Invite someone"
                            description="They get an email with a link to choose their name and password. The link works once, for 7 days."
                        />

                        {inviteLink && (
                            <div className="space-y-2 rounded-xl border bg-muted/40 p-4 text-sm">
                                <p>
                                    Link for{' '}
                                    <span className="font-medium">
                                        {inviteLink.email}
                                    </span>
                                    . Share it yourself if the email does not
                                    arrive; it is shown only now.
                                </p>
                                <div className="flex gap-2">
                                    <Input
                                        readOnly
                                        value={inviteLink.url}
                                        className="font-mono text-xs"
                                        onFocus={(e) => e.target.select()}
                                    />
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => copy(inviteLink.url)}
                                    >
                                        {copied === inviteLink.url ? (
                                            <Check />
                                        ) : (
                                            <Copy />
                                        )}
                                        Copy
                                    </Button>
                                </div>
                            </div>
                        )}

                        <Form
                            {...invite.form()}
                            options={{ preserveScroll: true }}
                            resetOnSuccess={['email']}
                            className="flex flex-col gap-3 sm:flex-row sm:items-start"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <div className="grid flex-1 gap-2">
                                        <Label
                                            htmlFor="invite_email"
                                            className="sr-only"
                                        >
                                            Email
                                        </Label>
                                        <Input
                                            id="invite_email"
                                            name="email"
                                            type="email"
                                            placeholder="name@example.com"
                                            required
                                        />
                                        <InputError message={errors.email} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label
                                            htmlFor="invite_role"
                                            className="sr-only"
                                        >
                                            Role
                                        </Label>
                                        <NativeSelect
                                            id="invite_role"
                                            name="role"
                                            defaultValue="user"
                                            className="sm:w-28"
                                        >
                                            <option value="user">User</option>
                                            <option value="admin">Admin</option>
                                        </NativeSelect>
                                        <InputError message={errors.role} />
                                    </div>
                                    <Button type="submit" disabled={processing}>
                                        {processing ? <Spinner /> : <Mail />}
                                        Invite
                                    </Button>
                                </>
                            )}
                        </Form>

                        {invitations.length > 0 && (
                            <div className="space-y-2">
                                <h3 className="text-sm font-medium">
                                    Waiting to join
                                </h3>
                                <ul className="divide-y rounded-xl border bg-card shadow-card">
                                    {invitations.map((invitation) => (
                                        <li
                                            key={invitation.id}
                                            className="flex flex-wrap items-center gap-3 p-4"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-medium">
                                                    {invitation.email}
                                                </p>
                                                <p className="text-sm text-muted-foreground">
                                                    {
                                                        ROLE_LABEL[
                                                            invitation.role
                                                        ]
                                                    }
                                                    {invitation.invited_by &&
                                                        `, invited by ${invitation.invited_by}`}
                                                    {' · '}
                                                    {invitation.expired ? (
                                                        <span className="text-destructive">
                                                            expired
                                                        </span>
                                                    ) : (
                                                        `expires ${invitation.expires}`
                                                    )}
                                                </p>
                                            </div>
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                onClick={() =>
                                                    router.post(
                                                        resendInvitation(
                                                            invitation.id,
                                                        ).url,
                                                        {},
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <RefreshCw />
                                                New link
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`Cancel the invitation for ${invitation.email}`}
                                                onClick={() =>
                                                    revoke(invitation)
                                                }
                                            >
                                                <X />
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </section>
                )}
            </div>
        </>
    );
}

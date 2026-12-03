import { Form, Head, router } from '@inertiajs/react';
import { Boxes, Check, Copy, Mail, RefreshCw, Trash2, X } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Monogram } from '@/components/kit/monogram';
import { Panel, PanelFoot } from '@/components/kit/panel';
import { Segmented } from '@/components/kit/segmented';
import { Tag } from '@/components/kit/tag';
import type { TagTone } from '@/components/kit/tag';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { FormFoot } from '@/layouts/settings/layout';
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
    new_workspace: boolean;
    invited_by: string | null;
    expired: boolean;
    expires: string;
};

type OtherWorkspace = {
    id: number;
    name: string;
    owner: string | null;
    members: number;
    servers: number;
    created: string | null;
};

type Props = {
    workspace: { name: string; primary: boolean } | null;
    canInviteWorkspace: boolean;
    workspaces: OtherWorkspace[];
    members: Member[];
    invitations: Invitation[];
    inviteLink: { email: string; url: string } | null;
};

const ROLE_HELP: Record<UserRole, string> = {
    owner: 'Owns the workspace. Can do everything.',
    admin: 'Can do everything, including adding, removing and wiping servers, and managing the team.',
    user: 'Uses the servers and sites: deploys, commands, logs, environment and databases. Cannot add, remove, wipe or restart servers, delete sites or databases, or change settings.',
};

const ROLE_LABEL: Record<UserRole, string> = {
    owner: 'Owner',
    admin: 'Admin',
    user: 'User',
};

const ROLE_TONE: Record<UserRole, TagTone> = {
    owner: 'lime',
    admin: 'info',
    user: 'muted',
};

export default function Team({
    workspace,
    canInviteWorkspace,
    workspaces,
    members,
    invitations,
    inviteLink,
}: Readonly<Props>) {
    const isAdmin = useIsAdmin();
    const [copied, copy] = useClipboard();
    const [access, setAccess] = useState<'team' | 'workspace'>('team');
    const separate = canInviteWorkspace && access === 'workspace';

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
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title={workspace?.name ?? 'Team'}
                    description="Everyone here shares this workspace's servers, sites and GitHub. Other workspaces can't see them."
                    action={
                        <span className="text-[12.5px] text-muted-foreground tabular-nums">
                            {members.length}{' '}
                            {members.length === 1 ? 'member' : 'members'}
                        </span>
                    }
                    flush
                    className={isAdmin ? 'xl:col-span-8' : 'xl:col-span-12'}
                >
                    <div className="data-table-wrap">
                        <table className="data-table">
                            <thead>
                                <tr>
                                    <th scope="col">Person</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">Joined</th>
                                    {isAdmin && (
                                        <th scope="col">
                                            <span className="sr-only">
                                                Actions
                                            </span>
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {members.map((member) => {
                                    const editable =
                                        isAdmin &&
                                        member.role !== 'owner' &&
                                        !member.is_me;

                                    return (
                                        <tr key={member.id}>
                                            <td>
                                                <div className="flex min-w-0 items-center gap-3">
                                                    <Monogram
                                                        name={member.name}
                                                        round
                                                    />
                                                    <div className="min-w-0">
                                                        <p className="flex items-center gap-2 font-semibold whitespace-nowrap">
                                                            {member.name}
                                                            {member.is_me && (
                                                                <Tag tone="lime">
                                                                    You
                                                                </Tag>
                                                            )}
                                                        </p>
                                                        <p className="truncate text-[12.5px] text-muted-foreground">
                                                            {member.email}
                                                        </p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td>
                                                {editable ? (
                                                    <NativeSelect
                                                        aria-label={`Role of ${member.name}`}
                                                        className="h-8 w-28 text-[13px]"
                                                        value={member.role}
                                                        onChange={(e) =>
                                                            router.put(
                                                                changeRole(
                                                                    member.id,
                                                                ).url,
                                                                {
                                                                    role: e
                                                                        .target
                                                                        .value,
                                                                },
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <option value="admin">
                                                            Admin
                                                        </option>
                                                        <option value="user">
                                                            User
                                                        </option>
                                                    </NativeSelect>
                                                ) : (
                                                    <Tag
                                                        tone={
                                                            ROLE_TONE[
                                                                member.role
                                                            ]
                                                        }
                                                    >
                                                        {
                                                            ROLE_LABEL[
                                                                member.role
                                                            ]
                                                        }
                                                    </Tag>
                                                )}
                                            </td>
                                            <td className="whitespace-nowrap text-muted-foreground">
                                                {member.joined ?? '—'}
                                            </td>
                                            {isAdmin && (
                                                <td className="w-12 text-right">
                                                    {editable && (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon-sm"
                                                            className="text-muted-foreground hover:bg-err-tint hover:text-err"
                                                            aria-label={`Remove ${member.name}`}
                                                            onClick={() =>
                                                                remove(member)
                                                            }
                                                        >
                                                            <Trash2 />
                                                        </Button>
                                                    )}
                                                </td>
                                            )}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <PanelFoot className="py-3">
                        <dl className="grid gap-1.5">
                            {(['admin', 'user'] as const).map((role) => (
                                <div key={role}>
                                    <dt className="inline font-semibold text-foreground">
                                        {ROLE_LABEL[role]}:
                                    </dt>{' '}
                                    <dd className="inline">
                                        {ROLE_HELP[role]}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </PanelFoot>
                </Panel>

                {isAdmin && (
                    <div className="flex min-w-0 flex-col gap-4 xl:col-span-4">
                        <Panel
                            title="Invite someone"
                            description="They get an email with a link to choose their name and password. The link works once, for 7 days."
                        >
                            {canInviteWorkspace && (
                                <div className="mb-4 grid gap-2">
                                    <Segmented
                                        label="Access"
                                        options={[
                                            ['team', 'Join this workspace'],
                                            [
                                                'workspace',
                                                'Their own workspace',
                                            ],
                                        ]}
                                        value={access}
                                        onChange={setAccess}
                                        className="w-full [&>button]:flex-1"
                                    />
                                    <p className="text-[12.5px] text-muted-foreground">
                                        {separate
                                            ? 'They get an empty workspace of their own, with their own servers, sites and GitHub. They can invite their own team. Neither of you sees into the other’s workspace.'
                                            : 'They share this workspace’s servers, sites and GitHub, with the role you choose.'}
                                    </p>
                                </div>
                            )}
                            {inviteLink && (
                                <div className="mb-4 space-y-2.5 rounded-[14px] bg-lime-soft p-3.5 text-[13px]">
                                    <p>
                                        Link for{' '}
                                        <span className="font-semibold">
                                            {inviteLink.email}
                                        </span>
                                        . Share it yourself if the email does
                                        not arrive; it is shown only now.
                                    </p>
                                    <div className="flex gap-2">
                                        <Input
                                            readOnly
                                            aria-label="Invitation link"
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
                            >
                                {({ processing, errors }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="new_workspace"
                                            value={separate ? '1' : '0'}
                                        />
                                        <div
                                            className={
                                                separate
                                                    ? 'grid gap-4'
                                                    : 'grid gap-4 sm:grid-cols-[1fr_8rem] xl:grid-cols-1'
                                            }
                                        >
                                            <div className="grid content-start gap-2">
                                                <Label htmlFor="invite_email">
                                                    Email
                                                </Label>
                                                <Input
                                                    id="invite_email"
                                                    name="email"
                                                    type="email"
                                                    placeholder="name@example.com"
                                                    required
                                                />
                                                <InputError
                                                    message={errors.email}
                                                />
                                            </div>
                                            {!separate && (
                                                <div className="grid content-start gap-2">
                                                    <Label htmlFor="invite_role">
                                                        Role
                                                    </Label>
                                                    <NativeSelect
                                                        id="invite_role"
                                                        name="role"
                                                        defaultValue="user"
                                                    >
                                                        <option value="user">
                                                            User
                                                        </option>
                                                        <option value="admin">
                                                            Admin
                                                        </option>
                                                    </NativeSelect>
                                                    <InputError
                                                        message={errors.role}
                                                    />
                                                </div>
                                            )}
                                        </div>
                                        <FormFoot className="mt-5">
                                            <Button
                                                type="submit"
                                                disabled={processing}
                                            >
                                                {processing ? (
                                                    <Spinner />
                                                ) : (
                                                    <Mail />
                                                )}
                                                Invite
                                            </Button>
                                        </FormFoot>
                                    </>
                                )}
                            </Form>
                        </Panel>

                        {invitations.length > 0 && (
                            <Panel
                                title="Waiting to join"
                                action={
                                    <span className="text-[12.5px] text-muted-foreground tabular-nums">
                                        {invitations.length}
                                    </span>
                                }
                                flush
                            >
                                <ul className="row-list border-t px-5">
                                    {invitations.map((invitation) => (
                                        <li key={invitation.id}>
                                            <Monogram
                                                name={invitation.email}
                                                icon={Mail}
                                                round
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-[13.5px] font-semibold">
                                                    {invitation.email}
                                                </p>
                                                <p className="text-[12.5px] text-muted-foreground">
                                                    {invitation.new_workspace
                                                        ? 'Own workspace'
                                                        : ROLE_LABEL[
                                                              invitation.role
                                                          ]}
                                                    {invitation.invited_by &&
                                                        `, invited by ${invitation.invited_by}`}
                                                    {' · '}
                                                    {invitation.expired ? (
                                                        <span className="font-semibold text-err">
                                                            expired
                                                        </span>
                                                    ) : (
                                                        `expires ${invitation.expires}`
                                                    )}
                                                </p>
                                            </div>
                                            <div className="flex shrink-0 items-center gap-1">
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
                                                    size="icon-sm"
                                                    className="text-muted-foreground hover:bg-err-tint hover:text-err"
                                                    aria-label={`Cancel the invitation for ${invitation.email}`}
                                                    onClick={() =>
                                                        revoke(invitation)
                                                    }
                                                >
                                                    <X />
                                                </Button>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        )}

                        {canInviteWorkspace && workspaces.length > 0 && (
                            <Panel
                                title="Other workspaces"
                                description="People you invited to workspaces of their own. You can't see their servers or sites."
                                action={
                                    <span className="text-[12.5px] text-muted-foreground tabular-nums">
                                        {workspaces.length}
                                    </span>
                                }
                                flush
                            >
                                <ul className="row-list border-t px-5">
                                    {workspaces.map((other) => (
                                        <li key={other.id}>
                                            <Monogram
                                                name={other.name}
                                                icon={Boxes}
                                                round
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-[13.5px] font-semibold">
                                                    {other.name}
                                                </p>
                                                <p className="truncate text-[12.5px] text-muted-foreground">
                                                    {other.owner ?? 'No owner'}
                                                    {' · '}
                                                    {other.members}{' '}
                                                    {other.members === 1
                                                        ? 'person'
                                                        : 'people'}
                                                    {', '}
                                                    {other.servers}{' '}
                                                    {other.servers === 1
                                                        ? 'server'
                                                        : 'servers'}
                                                </p>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </Panel>
                        )}
                    </div>
                )}
            </div>
        </>
    );
}

import { Form, Head, setLayoutProps } from '@inertiajs/react';
import { ArrowRight, CircleAlert, UserPlus } from 'lucide-react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { accept } from '@/routes/invitations';
import { login } from '@/routes';

type Props = {
    token: string;
    email: string | null;
    role: string | null;
    newWorkspace: boolean;
    inviter: string | null;
    invalid: boolean;
    passwordRules: string;
};

export default function AcceptInvitation({
    token,
    email,
    role,
    newWorkspace,
    inviter,
    invalid,
    passwordRules,
}: Readonly<Props>) {
    setLayoutProps(
        invalid
            ? {
                  title: 'This link no longer works',
                  description: 'Invitations work once, for 7 days.',
              }
            : AcceptInvitation.layout,
    );

    if (invalid) {
        return (
            <>
                <Head title="Invitation" />
                <div className="flex flex-col gap-5">
                    <p
                        role="alert"
                        className="flex items-start gap-2.5 rounded-[11px] bg-warn-tint px-3.5 py-3 text-[13px] font-semibold text-warn"
                    >
                        <CircleAlert
                            className="mt-px size-4 shrink-0"
                            aria-hidden
                        />
                        This invitation has expired, was cancelled, or was
                        already used. Ask an admin for a new link.
                    </p>
                    <p className="text-center text-[13px] text-muted-foreground">
                        Already have an account?{' '}
                        <TextLink href={login()}>Log in</TextLink>
                    </p>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Join the team" />
            <p className="mb-6 flex items-start gap-2.5 rounded-[11px] bg-lime-soft px-3.5 py-3 text-[13px] text-secondary-foreground">
                <UserPlus
                    className="mt-px size-4 shrink-0 text-lime-text"
                    aria-hidden
                />
                {newWorkspace ? (
                    <span>
                        {inviter ?? 'An admin'} invited you to{' '}
                        <span className="font-semibold text-foreground">
                            a workspace of your own
                        </span>
                        , for your own servers, sites and GitHub. Nobody else
                        sees them.
                    </span>
                ) : (
                    <span>
                        {inviter ?? 'An admin'} invited you as{' '}
                        <span className="font-semibold text-foreground">
                            {role}
                        </span>
                        .
                    </span>
                )}
            </p>
            <Form
                {...accept.form(token)}
                resetOnSuccess={['password', 'password_confirmation']}
                className="flex flex-col gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                value={email ?? ''}
                                className="h-11 text-muted-foreground"
                                readOnly
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>
                            <Input
                                id="name"
                                name="name"
                                autoComplete="name"
                                placeholder="Full name"
                                required
                                autoFocus
                                className="h-11"
                                aria-invalid={errors.name ? true : undefined}
                            />
                            <InputError message={errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="password">Password</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                autoComplete="new-password"
                                placeholder="Password"
                                required
                                passwordrules={passwordRules}
                                className="h-11"
                                aria-invalid={
                                    errors.password ? true : undefined
                                }
                            />
                            <InputError message={errors.password} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="password_confirmation">
                                Confirm password
                            </Label>
                            <PasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                autoComplete="new-password"
                                placeholder="Type it again"
                                required
                                passwordrules={passwordRules}
                                className="h-11"
                                aria-invalid={
                                    errors.password_confirmation
                                        ? true
                                        : undefined
                                }
                            />
                            <InputError
                                message={errors.password_confirmation}
                            />
                        </div>
                        <Button
                            type="submit"
                            size="lg"
                            className="mt-2 w-full"
                            disabled={processing}
                        >
                            {processing ? (
                                <Spinner />
                            ) : (
                                <ArrowRight
                                    aria-hidden
                                    className="order-last"
                                />
                            )}
                            Join
                        </Button>
                    </>
                )}
            </Form>
        </>
    );
}

AcceptInvitation.layout = {
    title: 'You are invited',
    description: 'Choose your name and a password to join the team.',
};

import { Form, Head, Link } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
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
    inviter: string | null;
    invalid: boolean;
    passwordRules: string;
};

export default function AcceptInvitation({
    token,
    email,
    role,
    inviter,
    invalid,
    passwordRules,
}: Readonly<Props>) {
    if (invalid) {
        return (
            <>
                <Head title="Invitation" />
                <div className="space-y-4 text-center text-sm">
                    <p>
                        This invitation has expired, was cancelled, or was
                        already used. Ask an admin for a new link.
                    </p>
                    <Link
                        href={login()}
                        className="underline underline-offset-4"
                    >
                        Log in
                    </Link>
                </div>
            </>
        );
    }

    return (
        <>
            <Head title="Join the team" />
            <p className="mb-6 text-center text-sm text-muted-foreground">
                {inviter ?? 'An admin'} invited you as{' '}
                <span className="font-medium text-foreground">{role}</span>.
            </p>
            <Form
                {...accept.form(token)}
                resetOnSuccess={['password', 'password_confirmation']}
            >
                {({ processing, errors }) => (
                    <div className="grid gap-6">
                        <div className="grid gap-2">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                value={email ?? ''}
                                readOnly
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>
                            <Input
                                id="name"
                                name="name"
                                autoComplete="name"
                                required
                                autoFocus
                            />
                            <InputError message={errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="password">Password</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                autoComplete="new-password"
                                required
                                passwordrules={passwordRules}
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
                                required
                                passwordrules={passwordRules}
                            />
                            <InputError
                                message={errors.password_confirmation}
                            />
                        </div>
                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                        >
                            {processing && <Spinner />}
                            Join
                        </Button>
                    </div>
                )}
            </Form>
        </>
    );
}

AcceptInvitation.layout = {
    title: 'Join the team',
    description: 'Choose your name and password',
};

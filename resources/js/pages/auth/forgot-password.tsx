import { Form, Head } from '@inertiajs/react';
import { CircleCheck, Send } from 'lucide-react';
import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { login } from '@/routes';
import { email } from '@/routes/password';

export default function ForgotPassword({ status }: { status?: string }) {
    return (
        <>
            <Head title="Forgot password" />

            {status && (
                <p
                    role="status"
                    className="mb-6 flex items-start gap-2.5 rounded-[11px] bg-ok-tint px-3.5 py-3 text-[13px] font-semibold text-ok"
                >
                    <CircleCheck
                        className="mt-px size-4 shrink-0"
                        aria-hidden
                    />
                    {status}
                </p>
            )}

            <Form {...email.form()} className="flex flex-col gap-5">
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="email">Email address</Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="off"
                                autoFocus
                                placeholder="you@company.com"
                                className="h-11"
                                aria-invalid={errors.email ? true : undefined}
                            />

                            <InputError message={errors.email} />
                        </div>

                        <Button
                            size="lg"
                            className="mt-2 w-full"
                            disabled={processing}
                            data-test="email-password-reset-link-button"
                        >
                            {processing ? <Spinner /> : <Send aria-hidden />}
                            Email password reset link
                        </Button>

                        <p className="text-center text-[13px] text-muted-foreground">
                            Remembered it?{' '}
                            <TextLink href={login()}>Back to log in</TextLink>
                        </p>
                    </>
                )}
            </Form>
        </>
    );
}

ForgotPassword.layout = {
    title: 'Forgot your password?',
    description:
        'It happens. Enter your email and we will send you a link to choose a new one.',
};

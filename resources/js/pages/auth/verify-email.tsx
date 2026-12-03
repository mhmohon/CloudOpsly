import { Form, Head } from '@inertiajs/react';
import { CircleCheck, Mail } from 'lucide-react';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { logout } from '@/routes';
import { send } from '@/routes/verification';

export default function VerifyEmail({ status }: { status?: string }) {
    return (
        <>
            <Head title="Email verification" />

            {status === 'verification-link-sent' && (
                <p
                    role="status"
                    className="mb-6 flex items-start gap-2.5 rounded-[11px] bg-ok-tint px-3.5 py-3 text-[13px] font-semibold text-ok"
                >
                    <CircleCheck
                        className="mt-px size-4 shrink-0"
                        aria-hidden
                    />
                    A new verification link has been sent to the email address
                    you provided during registration.
                </p>
            )}

            <Form {...send.form()} className="flex flex-col gap-5">
                {({ processing }) => (
                    <>
                        <Button
                            size="lg"
                            className="w-full"
                            disabled={processing}
                        >
                            {processing ? <Spinner /> : <Mail aria-hidden />}
                            Resend verification email
                        </Button>

                        <p className="text-center text-[13px] text-muted-foreground">
                            Wrong account?{' '}
                            <TextLink href={logout()}>Log out</TextLink>
                        </p>
                    </>
                )}
            </Form>
        </>
    );
}

VerifyEmail.layout = {
    title: 'Check your inbox',
    description:
        'We emailed you a link. Click it to verify your address, then come back here.',
};

import { Form, Head, usePage } from '@inertiajs/react';
import { Link } from '@inertiajs/react';
import { Check, CircleCheck } from 'lucide-react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/delete-user';
import InputError from '@/components/input-error';
import { Panel } from '@/components/kit/panel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { FormFoot, saveStatus } from '@/layouts/settings/layout';
import { edit } from '@/routes/profile';
import type { Auth } from '@/types';
import { send } from '@/routes/verification';

type PageProps = {
    auth: Auth;
};

export default function Profile({
    mustVerifyEmail,
    status,
}: {
    mustVerifyEmail: boolean;
    status?: string;
}) {
    const { auth } = usePage<PageProps>().props;

    return (
        <>
            <Head title="Profile settings" />

            <h2 className="sr-only">Profile settings</h2>

            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="Profile"
                    description="Update your name and email address"
                    className="xl:col-span-8"
                >
                    <Form
                        {...ProfileController.update.form()}
                        options={{
                            preserveScroll: true,
                        }}
                        setDefaultsOnSuccess
                    >
                        {({
                            processing,
                            errors,
                            isDirty,
                            recentlySuccessful,
                            reset,
                        }) => (
                            <>
                                <div className="grid gap-4 md:grid-cols-2">
                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="name">Name</Label>

                                        <Input
                                            id="name"
                                            defaultValue={auth.user.name}
                                            name="name"
                                            required
                                            autoComplete="name"
                                            placeholder="Full name"
                                        />

                                        <InputError message={errors.name} />
                                    </div>

                                    <div className="grid content-start gap-2">
                                        <Label htmlFor="email">
                                            Email address
                                        </Label>

                                        <Input
                                            id="email"
                                            type="email"
                                            defaultValue={auth.user.email}
                                            name="email"
                                            required
                                            autoComplete="username"
                                            placeholder="Email address"
                                        />

                                        <InputError message={errors.email} />
                                    </div>
                                </div>

                                {mustVerifyEmail &&
                                    auth.user.email_verified_at === null && (
                                        <div className="mt-4 space-y-3 rounded-[14px] bg-warn-tint p-3.5 text-[13px]">
                                            <p className="text-secondary-foreground">
                                                Your email address is
                                                unverified.{' '}
                                                <Link
                                                    href={send()}
                                                    as="button"
                                                    className="rounded-sm font-semibold text-lime-text underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                                >
                                                    Click here to re-send the
                                                    verification email.
                                                </Link>
                                            </p>

                                            {status ===
                                                'verification-link-sent' && (
                                                <p
                                                    role="status"
                                                    className="flex items-start gap-2 rounded-[11px] bg-ok-tint px-3 py-2 font-semibold text-ok"
                                                >
                                                    <CircleCheck
                                                        className="mt-px size-4 shrink-0"
                                                        aria-hidden
                                                    />
                                                    A new verification link has
                                                    been sent to your email
                                                    address.
                                                </p>
                                            )}
                                        </div>
                                    )}

                                <FormFoot
                                    status={saveStatus({
                                        dirty: isDirty,
                                        processing,
                                        saved: recentlySuccessful,
                                    })}
                                >
                                    {isDirty && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={() => reset()}
                                        >
                                            Discard
                                        </Button>
                                    )}
                                    <Button
                                        disabled={processing}
                                        data-test="update-profile-button"
                                    >
                                        {processing ? <Spinner /> : <Check />}
                                        Save
                                    </Button>
                                </FormFoot>
                            </>
                        )}
                    </Form>
                </Panel>

                <DeleteUser className="xl:col-span-4" />
            </div>
        </>
    );
}

Profile.layout = {
    breadcrumbs: [
        {
            title: 'Profile settings',
            href: edit(),
        },
    ],
};

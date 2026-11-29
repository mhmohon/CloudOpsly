import { Head } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { show } from '@/routes/github';

/**
 * Posts the App manifest to GitHub. GitHub only accepts it as a form post from the browser.
 */
export default function GitHubRegister({
    action,
    manifest,
}: Readonly<{ action: string; manifest: string }>) {
    const form = useRef<HTMLFormElement>(null);

    useEffect(() => {
        form.current?.submit();
    }, []);

    return (
        <>
            <Head title="Creating GitHub App" />
            <form
                ref={form}
                action={action}
                method="post"
                className="space-y-4"
            >
                <input type="hidden" name="manifest" value={manifest} />
                <p className="flex items-center gap-2 text-sm">
                    <Spinner />
                    Taking you to GitHub to confirm the new app…
                </p>
                <Button type="submit" variant="outline">
                    Continue to GitHub
                </Button>
                <p className="max-w-prose text-sm text-muted-foreground">
                    GitHub should show a short page with the app&apos;s name
                    filled in. If it shows a long, empty form instead, it asked
                    you to sign in or confirm your password first and dropped
                    the app&apos;s settings. Don&apos;t fill it in: come back
                    and click Create GitHub App again.
                </p>
            </form>
        </>
    );
}

GitHubRegister.layout = {
    breadcrumbs: [{ title: 'GitHub', href: show() }],
};

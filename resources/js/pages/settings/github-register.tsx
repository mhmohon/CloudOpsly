import { Head } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { Panel } from '@/components/kit/panel';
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
            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title={
                        <>
                            <Spinner />
                            Taking you to GitHub to confirm the new app…
                        </>
                    }
                    className="xl:col-span-8"
                >
                    <form ref={form} action={action} method="post">
                        <input type="hidden" name="manifest" value={manifest} />
                        <p className="max-w-prose text-[13px] text-muted-foreground">
                            GitHub should show a short page with the app&apos;s
                            name filled in. If it shows a long, empty form
                            instead, it asked you to sign in or confirm your
                            password first and dropped the app&apos;s settings.
                            Don&apos;t fill it in: come back and click Create
                            GitHub App again.
                        </p>
                        <Button
                            type="submit"
                            variant="outline"
                            className="mt-4"
                        >
                            Continue to GitHub
                            <ArrowRight aria-hidden />
                        </Button>
                    </form>
                </Panel>
            </div>
        </>
    );
}

GitHubRegister.layout = {
    breadcrumbs: [{ title: 'GitHub', href: show() }],
};

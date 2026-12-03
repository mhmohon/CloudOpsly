import { Head } from '@inertiajs/react';
import AppearanceTabs from '@/components/appearance-tabs';
import { Panel } from '@/components/kit/panel';
import { edit as editAppearance } from '@/routes/appearance';

export default function Appearance() {
    return (
        <>
            <Head title="Appearance settings" />

            <h2 className="sr-only">Appearance settings</h2>

            <div className="grid grid-cols-1 items-start gap-4 xl:grid-cols-12">
                <Panel
                    title="Appearance settings"
                    description="Update the appearance settings for your account"
                    className="xl:col-span-8"
                >
                    <AppearanceTabs />
                    <p className="mt-4 text-[12.5px] text-muted-foreground">
                        Only for you, on this device. It saves as soon as you
                        choose.
                    </p>
                </Panel>
            </div>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance settings',
            href: editAppearance(),
        },
    ],
};

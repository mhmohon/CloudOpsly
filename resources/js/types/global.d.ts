import type { AppVersionInfo } from '@/components/app-version';
import type { Auth } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            sidebarOpen: boolean;
            canRegister: boolean;
            openAlerts: number;
            appVersion: AppVersionInfo | null;
            [key: string]: unknown;
        };
    }
}

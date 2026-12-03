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
            palette?: {
                servers: { id: number; name: string; ip_address: string }[];
                sites: { id: number; domain: string }[];
                databases: { id: number; name: string }[];
            } | null;
            pulse: { servers: number; online: number; running: number } | null;
            appVersion: AppVersionInfo | null;
            [key: string]: unknown;
        };
    }
}

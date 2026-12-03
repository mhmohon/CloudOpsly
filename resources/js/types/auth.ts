export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    role: UserRole;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type UserRole = 'owner' | 'admin' | 'user';

export type Auth = {
    user: User;
    /** Owners and admins: they add, remove and wipe servers, and manage settings and the team. */
    isAdmin: boolean;
    /** Owners and admins of the panel owner's workspace: they also see the queue. */
    isPanelAdmin: boolean;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};

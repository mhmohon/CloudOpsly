export type ServerStatus =
    | 'connecting'
    | 'provisioning'
    | 'active'
    | 'failed'
    | 'wiping'
    | 'wiped';

export type SoftwareOptions = {
    php: string[];
    node: boolean;
    mysql: boolean;
    postgresql: boolean;
    redis: boolean;
};

export type PreflightCheck = {
    name: string;
    status: 'ok' | 'warn' | 'fail';
    message: string;
};

export type Preflight = {
    passed: boolean;
    needs_confirmation: boolean;
    checks: PreflightCheck[];
};

export type ServerStats = {
    cpus: number;
    load: [number, number, number];
    memory_total_mb: number;
    memory_used_mb: number;
    disk_total_gb: number;
    disk_used_gb: number;
    uptime_seconds: number;
    // Read since the server page shows more detail. Stats saved before then lack them.
    swap_total_mb?: number;
    swap_used_mb?: number;
    os?: string | null;
    hostname?: string | null;
    kernel?: string | null;
    arch?: string | null;
    virtualization?: string | null;
    cpu_model?: string | null;
    timezone?: string | null;
    updates?: number | null;
    security_updates?: number | null;
    reboot_required?: boolean;
    firewall?: string | null;
    disks?: {
        mount: string;
        type: string;
        total_bytes: number;
        used_bytes: number;
    }[];
    services?: { name: string; active: string; state: string }[];
    ports?: { address: string; program: string; public: boolean }[];
    cpu?: {
        busy: number;
        user: number;
        system: number;
        iowait: number;
        steal: number;
    } | null;
    cpu_processes?: {
        pid: number;
        user: string;
        cpu: number;
        memory: number;
        rss_mb: number;
        command: string;
    }[];
    processes?: {
        pid: number;
        user: string;
        cpu: number;
        memory: number;
        rss_mb: number;
        command: string;
    }[];
};

export type InstalledSoftware = {
    php?: Record<string, string>;
    [name: string]: string | Record<string, string> | undefined;
};

export type ServerListItem = {
    id: number;
    name: string;
    ip_address: string;
    status: ServerStatus;
    os_name: string | null;
    php: string[];
    created_at: string | null;
};

export type ServerDetail = {
    id: number;
    name: string;
    ip_address: string;
    ssh_port: number;
    ssh_user: string;
    status: ServerStatus;
    os_name: string | null;
    options: SoftwareOptions | null;
    preflight: Preflight | null;
    software: InstalledSoftware;
    stats: ServerStats | null;
    stats_updated_at: string | null;
    provisioned_at: string | null;
    host_key_fingerprint: string | null;
    services: string[];
};

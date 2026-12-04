export type ServerStatus =
    | 'connecting'
    | 'provisioning'
    | 'active'
    | 'failed'
    | 'wiping'
    | 'wiped';

export type SoftwareOptions = {
    php: string[];
    /** Node.js major versions. Servers added before several could be chosen have `true`. */
    node: string[] | boolean;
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
    /** Node.js releases by major version, such as { "22": "22.21.1" }. */
    node_versions?: Record<string, string>;
    /** What the php and node commands run. */
    defaults?: { php?: string; node?: string };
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
    update_settings: UpdateSettings;
    last_seen_at: string | null;
};

export type UpdateSettings = {
    enabled: boolean;
    reboot: boolean;
    reboot_time: string;
    saved: boolean;
};

export type AlertSummary = {
    id: number;
    type: string;
    severity: 'critical' | 'warning';
    title: string;
    message: string;
    server: { id: number; name: string } | null;
    site: { id: number; domain: string } | null;
    opened_at: string;
    last_seen_at: string;
    resolved_at: string | null;
};

export type UpgradablePackage = {
    name: string;
    from: string;
    to: string;
    security: boolean;
};

export type MetricPoint = {
    t: string;
    cpu: number | null;
    memory: number;
    disk: number;
    load: number;
};

export type BackupRun = {
    id: number;
    status: 'running' | 'succeeded' | 'failed';
    files: {
        type: 'database' | 'site';
        name: string;
        engine: string | null;
        size: number | null;
    }[];
    size_bytes: number | null;
    error: string | null;
    task_id: number | null;
    user: string | null;
    created_at: string | null;
    finished_at: string | null;
};

export type RuntimeAction = 'install' | 'remove' | 'default';

/** One PHP or Node.js version a server could run. */
export type RuntimeVersion = {
    version: string;
    /** The exact release installed, or null when it isn't. */
    installed: string | null;
    default: boolean;
    end_of_life: boolean;
    supported_until: string | null;
    /** How many sites on the server run it. */
    sites: number;
    /** A change waiting or running for this version. */
    pending: RuntimeAction | null;
};

export type ServerRuntimes = {
    php: RuntimeVersion[];
    node: RuntimeVersion[];
};

export type AgentKind = 'openclaw' | 'claude-code' | 'codex';

/** An AI agent the panel can install. */
export type AgentOffer = {
    kind: AgentKind;
    label: string;
    description: string;
    providers: { value: 'anthropic' | 'openai'; label: string }[];
};

/** One message to an agent, with its answer. */
export type AgentMessage = {
    id: number;
    prompt: string;
    reply: string;
    status: 'pending' | 'running' | 'succeeded' | 'failed';
    error: string | null;
    user: string | null;
    created_at: string | null;
};

export type InstalledAgent = {
    id: number;
    kind: AgentKind;
    label: string;
    provider: string;
    status: 'installing' | 'active' | 'failed' | 'removing';
    version: string | null;
    sudo: boolean;
    /** The Linux user it runs as. */
    user: string;
    /** OpenClaw's gateway, on the server's loopback address. */
    gateway_port: number | null;
    /** The latest install or removal. */
    task_id: number | null;
    /** The current conversation, oldest first. */
    messages: AgentMessage[];
};

export type ServerAgents = {
    catalog: AgentOffer[];
    installed: InstalledAgent[];
    ssh: { user: string; host: string; port: number };
};

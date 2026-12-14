export type SiteStatus = 'creating' | 'active' | 'failed' | 'deleting';

export type SiteTypeValue = 'laravel' | 'php' | 'static' | 'node' | 'wordpress';

export type DeploymentStatus =
    | 'waiting'
    | 'queued'
    | 'running'
    | 'succeeded'
    | 'failed'
    | 'skipped';

export type SiteSummary = {
    id: number;
    domain: string;
    url: string;
    type: SiteTypeValue;
    type_label: string;
    status: SiteStatus;
    repository: string | null;
    branch: string | null;
    ssl: boolean;
    is_test_domain: boolean;
    server: { id: number; name: string } | null;
};

export type DeploymentItem = {
    id: number;
    trigger: 'create' | 'manual' | 'push' | 'rollback' | 'hook';
    status: DeploymentStatus;
    release: string;
    commit_sha: string | null;
    commit_message: string | null;
    commit_author: string | null;
    note: string | null;
    task_id: number | null;
    user: string | null;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    can_rollback?: boolean;
    live?: boolean;
    site?: { id: number; domain: string } | null;
};

/** Whether a push to the site's branch would reach the panel and deploy, link by link. */
export type AutoDeployCheckResult = {
    passed: boolean;
    checked_at: string;
    items: {
        label: string;
        status: 'ok' | 'warning' | 'failed';
        detail: string;
    }[];
};

export type SiteDetail = SiteSummary & {
    aliases: string[];
    redirect_aliases: boolean;
    php_version: string | null;
    node_port: number | null;
    node_version: string | null;
    web_directory: string;
    deploy_script: string | null;
    auto_deploy: boolean;
    wait_for_checks: boolean;
    deploy_hook_url: string | null;
    auto_deploy_check: AutoDeployCheckResult | null;
    via_github_app: boolean;
    /** Set when the code is read with the site's own deploy key instead of the GitHub App. */
    deploy_key: { public_key: string; add_url: string } | null;
    spa_fallback: boolean;
    scheduler: boolean;
    ssl_status: 'none' | 'pending' | 'issued' | 'failed';
    ssl_error: string | null;
    ssl_expires_at: string | null;
    uptime: {
        status: 'up' | 'down' | null;
        response_ms: number | null;
        error: string | null;
        checked_at: string;
    } | null;
    current_release: string | null;
    system_user: string;
    root_path: string;
    wordpress_target: string | null;
    wordpress_admin_user: string | null;
    has_environment: boolean;
    log_sources: { key: string; label: string }[];
    uses_releases: boolean;
    server_ip: string;
    server_php: string[];
    server_node: string[];
};

export type DatabaseItem = {
    id: number;
    name: string;
    username: string;
    engine: 'mysql' | 'postgresql';
    engine_label: string;
    port: number;
    status: 'creating' | 'active' | 'failed' | 'deleting';
    server: { id: number; name: string; ip_address: string };
    site: { id: number; domain: string } | null;
};

export type DaemonItem = {
    id: number;
    command: string;
    processes: number;
    status: string;
};

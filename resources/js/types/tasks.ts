export type TaskStatus = 'pending' | 'running' | 'succeeded' | 'failed';

export type StepStatus =
    | 'pending'
    | 'running'
    | 'done'
    | 'warning'
    | 'failed'
    | 'skipped';

export type TaskServer = {
    id: number;
    name: string;
    ip_address: string;
};

export type TaskSummary = {
    id: number;
    name: string;
    status: TaskStatus;
    server: TaskServer | null;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
};

export type TaskDetail = TaskSummary & {
    steps: { name: string; status: StepStatus }[];
    output: string;
    exit_code: number | null;
    error: string | null;
    started_by: string | null;
    retry_of_id: number | null;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export function isFinished(status: TaskStatus): boolean {
    return status === 'succeeded' || status === 'failed';
}

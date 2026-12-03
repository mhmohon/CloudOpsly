<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One run of a backup plan, and the files it uploaded.
 *
 * @property list<array{type: string, id: int, name: string, engine?: string, key: string, size: int|null}> $files
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
class Backup extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    protected $fillable = [
        'backup_plan_id',
        'server_id',
        'task_id',
        'user_id',
        'status',
        'files',
        'size_bytes',
        'error',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'files' => 'array',
            'size_bytes' => 'integer',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<BackupPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(BackupPlan::class, 'backup_plan_id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

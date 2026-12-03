<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
use Database\Factories\DeploymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One deploy of a site: a fresh release, or a switch back to an earlier one.
 *
 * @property DeploymentStatus $status
 */
class Deployment extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'site';

    /** @use HasFactory<DeploymentFactory> */
    use HasFactory;

    public const TRIGGER_CREATE = 'create';

    public const TRIGGER_MANUAL = 'manual';

    public const TRIGGER_PUSH = 'push';

    public const TRIGGER_ROLLBACK = 'rollback';

    /** Started through the site's deploy hook URL, usually by a CI job. */
    public const TRIGGER_HOOK = 'hook';

    protected $fillable = [
        'site_id',
        'task_id',
        'user_id',
        'rollback_of_id',
        'trigger',
        'status',
        'release',
        'commit_sha',
        'commit_message',
        'commit_author',
        'note',
        'github_deployment_id',
    ];

    protected function casts(): array
    {
        return ['status' => DeploymentStatus::class, 'github_deployment_id' => 'integer'];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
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

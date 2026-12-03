<?php

namespace App\Models\Concerns;

use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For models a workspace owns directly. In a logged-in request only the person's own
 * workspace's rows are found, so another workspace's id in a URL is simply not found.
 * New rows join the person's workspace unless one is given; outside a request, the primary one.
 *
 * @property int|null $workspace_id
 * @property-read Workspace|null $workspace
 */
trait BelongsToWorkspace
{
    public static function bootBelongsToWorkspace(): void
    {
        static::addGlobalScope('workspace', function (Builder $query) {
            $id = Workspace::currentId();

            if ($id !== null) {
                $query->where($query->qualifyColumn('workspace_id'), $id);
            }
        });

        static::creating(function (Model $model) {
            if ($model->getAttribute('workspace_id') === null) {
                $model->setAttribute('workspace_id', Workspace::currentId() ?? Workspace::primaryId());
            }
        });
    }

    /**
     * Rows of one workspace, whoever is asking. For jobs and webhooks, which have no person.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeInWorkspace(Builder $query, int $workspaceId): Builder
    {
        return $query->withoutGlobalScope('workspace')->where($query->qualifyColumn('workspace_id'), $workspaceId);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}

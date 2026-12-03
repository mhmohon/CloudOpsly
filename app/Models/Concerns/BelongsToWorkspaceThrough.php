<?php

namespace App\Models\Concerns;

use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

/**
 * For models that belong to a workspace through a parent, such as a site through its
 * server. In a logged-in request only rows whose parent is in the person's workspace are found.
 *
 * The model names the parent relation in WORKSPACE_THROUGH.
 */
trait BelongsToWorkspaceThrough
{
    public static function bootBelongsToWorkspaceThrough(): void
    {
        static::addGlobalScope('workspace', function (Builder $query) {
            if (Workspace::currentId() !== null) {
                $query->whereHas(static::WORKSPACE_THROUGH);
            }
        });
    }
}

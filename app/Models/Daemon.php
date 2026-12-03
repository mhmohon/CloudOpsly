<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A long-running command for a site, kept alive by Supervisor.
 */
class Daemon extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'site';

    protected $fillable = ['site_id', 'command', 'processes', 'status'];

    protected function casts(): array
    {
        return ['processes' => 'integer'];
    }

    /** The Supervisor program name. */
    public function programName(): string
    {
        return $this->site->system_user.'-daemon-'.$this->id;
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}

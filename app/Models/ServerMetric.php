<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reading of a server's CPU, memory, disk and load, taken by the monitor.
 *
 * @property float|null $cpu
 * @property float $memory
 * @property float $disk
 * @property float $load
 * @property CarbonImmutable $created_at
 */
class ServerMetric extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    public const UPDATED_AT = null;

    protected $fillable = ['server_id', 'cpu', 'memory', 'disk', 'load', 'created_at'];

    protected function casts(): array
    {
        return [
            'cpu' => 'float',
            'memory' => 'float',
            'disk' => 'float',
            'load' => 'float',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}

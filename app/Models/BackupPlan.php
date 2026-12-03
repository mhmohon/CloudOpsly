<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What to back up on one server, how often, and how many backups to keep.
 *
 * @property list<int> $databases
 * @property list<int> $sites
 * @property CarbonImmutable|null $next_run_at
 * @property CarbonImmutable|null $last_run_at
 */
class BackupPlan extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    public const FREQUENCIES = ['hourly', 'daily', 'weekly'];

    protected $fillable = [
        'name',
        'server_id',
        'backup_storage_id',
        'databases',
        'sites',
        'frequency',
        'time',
        'weekday',
        'keep',
        'enabled',
        'next_run_at',
        'last_run_at',
    ];

    protected function casts(): array
    {
        return [
            'databases' => 'array',
            'sites' => 'array',
            'weekday' => 'integer',
            'keep' => 'integer',
            'enabled' => 'boolean',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    public function cron(): string
    {
        [$hour, $minute] = array_map('intval', explode(':', $this->time));

        return match ($this->frequency) {
            'hourly' => "{$minute} * * * *",
            'weekly' => "{$minute} {$hour} * * ".($this->weekday ?? 0),
            default => "{$minute} {$hour} * * *",
        };
    }

    /**
     * When the plan runs next after $after, in the panel's time zone.
     */
    public function nextRunAfter(?CarbonImmutable $after = null): CarbonImmutable
    {
        $next = (new CronExpression($this->cron()))
            ->getNextRunDate(($after ?? now())->toDateTime(), 0, false, config('app.timezone'));

        return CarbonImmutable::instance($next);
    }

    public function scheduleNext(): static
    {
        $this->next_run_at = $this->enabled ? $this->nextRunAfter() : null;

        return $this;
    }

    public function describeSchedule(): string
    {
        $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        return match ($this->frequency) {
            'hourly' => 'Every hour at :'.substr($this->time, 3, 2),
            'weekly' => 'Every '.$days[$this->weekday ?? 0].' at '.$this->time,
            default => 'Every day at '.$this->time,
        };
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<BackupStorage, $this> */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(BackupStorage::class, 'backup_storage_id');
    }

    /** @return HasMany<Backup, $this> */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }
}

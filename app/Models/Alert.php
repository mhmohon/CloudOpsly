<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the monitor found wrong, from when it was first seen until it went away.
 *
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable|null $resolved_at
 */
class Alert extends Model
{
    protected static function booted(): void
    {
        // An alert is about a server, a site, or both: it belongs to their workspace.
        static::addGlobalScope('workspace', function (Builder $query) {
            if (Workspace::currentId() !== null) {
                $query->where(fn (Builder $query) => $query->whereHas('server')->orWhereHas('site'));
            }
        });
    }

    public const CRITICAL = 'critical';

    public const WARNING = 'warning';

    protected $fillable = [
        'key',
        'type',
        'severity',
        'server_id',
        'site_id',
        'title',
        'message',
        'opened_at',
        'last_seen_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<Alert>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('resolved_at');
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }

    /**
     * The workspace whose servers or sites the alert is about.
     */
    public function workspaceId(): ?int
    {
        return $this->server->workspace_id ?? $this->site?->server->workspace_id;
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSummary(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'severity' => $this->severity,
            'title' => $this->title,
            'message' => $this->message,
            'server' => $this->server?->only('id', 'name'),
            'site' => $this->site?->only('id', 'domain'),
            'opened_at' => $this->opened_at->toIso8601String(),
            'last_seen_at' => $this->last_seen_at->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}

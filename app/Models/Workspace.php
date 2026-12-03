<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/**
 * A separate part of the panel with its own people, servers, sites, GitHub App, SSH keys,
 * backup storage, notifications and monitoring. Nobody sees another workspace's things.
 *
 * The primary workspace is the panel owner's. Its owner can invite people to workspaces of their own.
 *
 * @property int $id
 * @property string $name
 * @property bool $primary
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Workspace extends Model
{
    /** @use HasFactory<WorkspaceFactory> */
    use HasFactory;

    protected $fillable = ['name', 'primary'];

    protected function casts(): array
    {
        return ['primary' => 'boolean'];
    }

    /**
     * The workspace of the person making this request, or null outside one, such as in
     * queued jobs, the scheduler and GitHub's webhooks, which then see every workspace.
     */
    public static function currentId(): ?int
    {
        $user = Auth::user();

        return $user instanceof User ? $user->workspace_id : null;
    }

    /**
     * The workspace of the person making this request. For code that only runs for a logged-in person.
     */
    public static function requireCurrentId(): int
    {
        return self::currentId() ?? throw new \LogicException('There is no current workspace outside a logged-in request.');
    }

    public static function primary(): ?self
    {
        return self::query()->where('primary', true)->orderBy('id')->first();
    }

    /**
     * The primary workspace's id, made on first use. Things made outside a logged-in
     * request without a workspace, such as a server imported on the command line, go here.
     */
    public static function primaryId(): int
    {
        return self::primary()->id ?? self::query()->create(['name' => 'Main workspace', 'primary' => true])->id;
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Server, $this> */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }
}

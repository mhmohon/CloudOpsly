<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A workspace's own private GitHub App, made on the GitHub account of whoever connects it.
 * A workspace has at most one.
 */
class GithubApp extends Model
{
    use Concerns\BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'app_id',
        'slug',
        'name',
        'client_id',
        'client_secret',
        'private_key',
        'webhook_secret',
        'owner_login',
        'html_url',
    ];

    protected $hidden = ['client_secret', 'private_key', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'app_id' => 'integer',
            'client_secret' => 'encrypted',
            'private_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
        ];
    }

    /**
     * The current person's workspace's app. Null outside a logged-in request.
     */
    public static function current(): ?self
    {
        $workspaceId = Workspace::currentId();

        return $workspaceId === null ? null : self::forWorkspace($workspaceId);
    }

    public static function forWorkspace(int $workspaceId): ?self
    {
        return self::query()->inWorkspace($workspaceId)->latest('id')->first();
    }
}

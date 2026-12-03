<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account or organisation the GitHub App is installed on.
 *
 * @property array<string, string>|null $permissions What GitHub granted, such as ['contents' => 'read'].
 */
class GithubInstallation extends Model
{
    use Concerns\BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'installation_id',
        'account_login',
        'account_type',
        'avatar_url',
        'repository_selection',
        'permissions',
    ];

    protected function casts(): array
    {
        return ['installation_id' => 'integer', 'permissions' => 'array'];
    }

    /**
     * Whether the installation was granted a permission at the given level or higher.
     * Installations synced before permissions were recorded are assumed to have it.
     */
    public function can(string $permission, string $level = 'read'): bool
    {
        if ($this->permissions === null) {
            return true;
        }

        $granted = $this->permissions[$permission] ?? null;

        return $level === 'read' ? in_array($granted, ['read', 'write'], true) : $granted === 'write';
    }

    /** @return HasMany<Site, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }
}

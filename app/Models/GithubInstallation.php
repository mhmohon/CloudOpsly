<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An account or organisation the GitHub App is installed on.
 */
class GithubInstallation extends Model
{
    protected $fillable = [
        'installation_id',
        'account_login',
        'account_type',
        'avatar_url',
        'repository_selection',
    ];

    protected function casts(): array
    {
        return ['installation_id' => 'integer'];
    }

    /** @return HasMany<Site, $this> */
    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }
}

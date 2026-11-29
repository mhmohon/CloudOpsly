<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The panel's own private GitHub App. There is at most one.
 */
class GithubApp extends Model
{
    protected $fillable = [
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

    public static function current(): ?self
    {
        return self::query()->latest('id')->first();
    }
}

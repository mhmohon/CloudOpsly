<?php

namespace App\Models;

use Database\Factories\RedisUserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A site's own Redis ACL user. It reaches only keys and channels that start with its
 * prefix, and uses two Redis databases no other site is given: one for queues and
 * Horizon, one for the cache and sessions.
 *
 * @property int $database
 * @property int $cache_database
 */
class RedisUser extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    /** @use HasFactory<RedisUserFactory> */
    use HasFactory;

    public const STATUS_CREATING = 'creating';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REMOVING = 'removing';

    public const PORT = 6379;

    /** How many Redis databases the panel configures on a server. */
    public const DATABASES = 256;

    /** 0 and 1 are left to anything on the server the panel did not set up. */
    public const FIRST_DATABASE = 2;

    protected $fillable = [
        'server_id',
        'site_id',
        'username',
        'password',
        'prefix',
        'database',
        'cache_database',
        'status',
    ];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'database' => 'integer',
            'cache_database' => 'integer',
        ];
    }

    /** Letters and numbers only, so it is safe in Redis commands, shell quoting and PHP. */
    public static function generatePassword(): string
    {
        return Str::password(40, symbols: false);
    }

    /**
     * The first free pair of databases on the server, or null when all are taken.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function freeDatabases(Server $server): ?array
    {
        $taken = self::query()->where('server_id', $server->id)->pluck('database')->all();

        for ($database = self::FIRST_DATABASE; $database + 1 < self::DATABASES; $database += 2) {
            if (! in_array($database, $taken, true)) {
                return [$database, $database + 1];
            }
        }

        return null;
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
}

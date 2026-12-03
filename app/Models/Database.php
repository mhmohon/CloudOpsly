<?php

namespace App\Models;

use App\Enums\DatabaseEngine;
use Database\Factories\DatabaseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A MySQL or PostgreSQL database, with its own user, on a server.
 *
 * @property DatabaseEngine $engine
 */
class Database extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    /** @use HasFactory<DatabaseFactory> */
    use HasFactory;

    public const STATUS_CREATING = 'creating';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_DELETING = 'deleting';

    protected $fillable = [
        'server_id',
        'site_id',
        'engine',
        'name',
        'username',
        'password',
        'status',
    ];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'engine' => DatabaseEngine::class,
            'password' => 'encrypted',
        ];
    }

    /** Letters and numbers only, so it is safe inside SQL and shell quoting. */
    public static function generatePassword(): string
    {
        return Str::password(32, symbols: false);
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

<?php

namespace App\Models;

use App\Backups\S3Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An S3-compatible bucket backups are uploaded to: AWS S3, Cloudflare R2, Backblaze B2,
 * DigitalOcean Spaces, Wasabi, MinIO and others.
 *
 * Its keys stay in the panel. Servers upload through links the panel signs for each run.
 */
class BackupStorage extends Model
{
    use Concerns\BelongsToWorkspace;

    protected $fillable = [
        'workspace_id',
        'name',
        'endpoint',
        'region',
        'bucket',
        'path_prefix',
        'access_key',
        'secret_key',
        'path_style',
    ];

    protected $hidden = ['access_key', 'secret_key'];

    protected function casts(): array
    {
        return [
            'access_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'path_style' => 'boolean',
        ];
    }

    public function client(): S3Client
    {
        return new S3Client($this);
    }

    /** The prefix every object key starts with, without slashes at either end. */
    public function prefix(): string
    {
        return trim((string) $this->path_prefix, '/');
    }

    /** @return HasMany<BackupPlan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(BackupPlan::class);
    }
}

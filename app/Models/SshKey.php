<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person's public SSH key. The panel installs every key for each server's
 * login user and for every site user, so the person can log in as any of them.
 */
class SshKey extends Model
{
    protected $fillable = ['name', 'public_key', 'fingerprint', 'user_id'];

    /**
     * The authorized_keys lines to install, oldest first.
     *
     * @return list<string>
     */
    public static function lines(): array
    {
        return array_values(self::query()->orderBy('id')->get()->map(fn (self $key): string => $key->public_key)->all());
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

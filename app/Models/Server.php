<?php

namespace App\Models;

use App\Enums\ServerStatus;
use App\Ssh\KeyPair;
use Carbon\CarbonImmutable;
use Database\Factories\ServerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A managed Ubuntu server the panel controls over SSH.
 *
 * @property ServerStatus $status
 * @property CarbonImmutable|null $provisioned_at
 */
class Server extends Model
{
    /** @use HasFactory<ServerFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'ip_address',
        'ssh_port',
        'ssh_user',
        'status',
        'private_key',
        'public_key',
        'host_key_fingerprint',
        'os_name',
        'os_version',
        'provisioned_at',
    ];

    protected $hidden = [
        'private_key',
    ];

    protected function casts(): array
    {
        return [
            'status' => ServerStatus::class,
            'ssh_port' => 'integer',
            'private_key' => 'encrypted',
            'provisioned_at' => 'datetime',
        ];
    }

    /**
     * Give the server a fresh SSH key pair. The private key is stored encrypted.
     */
    public function assignNewKeyPair(): static
    {
        $keys = KeyPair::generate('panel@'.$this->name);

        $this->private_key = $keys->privateKey;
        $this->public_key = $keys->publicKey;

        return $this;
    }

    /**
     * The lock key that serialises tasks changing this server's shared state.
     */
    public function lockKey(): string
    {
        return 'server:'.$this->id;
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }
}

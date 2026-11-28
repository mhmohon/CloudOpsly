<?php

namespace Database\Factories;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Ssh\KeyPair;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Server>
 */
class ServerFactory extends Factory
{
    public function definition(): array
    {
        $keys = KeyPair::generate('panel@test');

        return [
            'name' => fake()->unique()->domainWord(),
            'ip_address' => fake()->unique()->ipv4(),
            'ssh_port' => 22,
            'ssh_user' => 'root',
            'status' => ServerStatus::Active,
            'private_key' => $keys->privateKey,
            'public_key' => $keys->publicKey,
        ];
    }
}

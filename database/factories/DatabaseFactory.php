<?php

namespace Database\Factories;

use App\Enums\DatabaseEngine;
use App\Models\Database;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Database>
 */
class DatabaseFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->lexify('db_????????');

        return [
            'server_id' => Server::factory(),
            'engine' => DatabaseEngine::MySql,
            'name' => $name,
            'username' => $name,
            'password' => Database::generatePassword(),
            'status' => Database::STATUS_ACTIVE,
        ];
    }
}

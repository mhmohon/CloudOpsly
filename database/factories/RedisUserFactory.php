<?php

namespace Database\Factories;

use App\Models\RedisUser;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RedisUser>
 */
class RedisUserFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'server_id' => fn (array $attributes) => Site::query()->whereKey($attributes['site_id'])->firstOrFail()->server_id,
            'username' => fn (array $attributes) => Site::query()->whereKey($attributes['site_id'])->firstOrFail()->system_user,
            'prefix' => fn (array $attributes) => $attributes['username'].':',
            'password' => RedisUser::generatePassword(),
            'database' => RedisUser::FIRST_DATABASE,
            'cache_database' => RedisUser::FIRST_DATABASE + 1,
            'status' => RedisUser::STATUS_ACTIVE,
        ];
    }
}

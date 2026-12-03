<?php

namespace Database\Factories;

use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Workspace>
 */
class WorkspaceFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'primary' => false,
        ];
    }

    /**
     * The workspace most tests share: the primary one, made the first time it is needed.
     */
    public static function shared(): int
    {
        return Workspace::primaryId();
    }
}

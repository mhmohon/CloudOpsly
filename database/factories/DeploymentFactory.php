<?php

namespace Database\Factories;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Deployment>
 */
class DeploymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'trigger' => Deployment::TRIGGER_MANUAL,
            'status' => DeploymentStatus::Succeeded,
            'release' => fake()->unique()->numerify('20261128######'),
            'commit_sha' => fake()->sha1(),
            'commit_message' => 'Update the homepage',
            'commit_author' => 'Dev',
        ];
    }
}

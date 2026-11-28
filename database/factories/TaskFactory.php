<?php

namespace Database\Factories;

use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Task>
 */
class TaskFactory extends Factory
{
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'name' => 'Run diagnostics',
            'status' => TaskStatus::Pending,
            'lock_key' => fn (array $attributes) => 'server:'.$attributes['server_id'],
            'script' => "#!/usr/bin/env bash\necho hello\n",
            'steps' => [],
            'timeout' => 120,
        ];
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => TaskStatus::Failed,
            'output' => "::step:: Checking\nboom\n",
            'steps' => [['name' => 'Checking', 'status' => Task::STEP_FAILED]],
            'exit_code' => 1,
            'error' => 'The script exited with status 1.',
            'started_at' => now()->subMinute(),
            'finished_at' => now(),
        ]);
    }
}

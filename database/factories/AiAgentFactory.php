<?php

namespace Database\Factories;

use App\Models\AiAgent;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiAgent>
 */
class AiAgentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'kind' => 'claude-code',
            'provider' => 'anthropic',
            'api_key' => 'sk-ant-test-'.str_repeat('a', 32),
            'gateway_token' => null,
            'sudo' => false,
            'status' => AiAgent::STATUS_ACTIVE,
            'version' => '2.1.336',
            'conversation' => 1,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Site>
 */
class SiteFactory extends Factory
{
    public function definition(): array
    {
        $domain = Str::lower(fake()->unique()->domainWord()).'.test';

        return [
            'server_id' => Server::factory()->state([
                'status' => ServerStatus::Active,
                'software' => ['nginx' => '1.24.0', 'php' => ['8.4' => '8.4.28', '8.5' => '8.5.13'], 'node' => '26.13.1', 'mysql' => '8.0.46', 'postgresql' => '16.15'],
            ]),
            'domain' => $domain,
            'aliases' => [],
            'type' => SiteType::Laravel,
            'status' => SiteStatus::Active,
            'system_user' => str_replace(['.', '-'], '', $domain),
            'repository' => 'acme/'.Str::before($domain, '.'),
            'branch' => 'main',
            'php_version' => '8.5',
            'web_directory' => 'public',
            'deploy_script' => SiteType::Laravel->defaultDeployScript(),
            'auto_deploy' => true,
            'ssl_status' => 'none',
        ];
    }
}

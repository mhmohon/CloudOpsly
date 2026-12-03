<?php

namespace Tests\Feature;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_it_counts_deploys_a_day_for_the_last_two_weeks()
    {
        $this->actingAs(User::factory()->create());
        Deployment::factory()->create(['status' => DeploymentStatus::Failed]);
        Deployment::factory()->create()->forceFill(['created_at' => now()->subDays(2)])->save();
        Deployment::factory()->create()->forceFill(['created_at' => now()->subDays(9)])->save();
        Deployment::factory()->create()->forceFill(['created_at' => now()->subDays(30)])->save();

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->has('trend.deploys', 14)
            ->where('trend.deploys.13', 1)
            ->where('trend.deploys.11', 1)
            ->where('trend.deploys.4', 1)
            ->where('trend.week', 2)
            ->where('trend.previousWeek', 1)
            ->where('trend.weekFailed', 1));
    }
}

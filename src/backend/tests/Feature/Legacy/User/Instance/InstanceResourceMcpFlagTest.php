<?php

namespace Tests\Feature\Legacy\User\Instance;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The project show payload's `plan_settings.wordpress_mcp_enabled` (1.x
 * `InstanceResource`): the paid plan's Developer Tools switch, off in
 * Community, which has no plans.
 */
class InstanceResourceMcpFlagTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_plan_settings_includes_wordpress_mcp_enabled(): void
    {
        $user = User::factory()->create();

        $application = $this->syncedApplication($user);

        $payload = $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
            ->getJson("/api/projects/{$application->id}")
            ->assertOk()
            ->json('data');

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('plan_settings', $payload);
        $this->assertArrayHasKey('wordpress_mcp_enabled', $payload['plan_settings']);
        $this->assertIsBool($payload['plan_settings']['wordpress_mcp_enabled']);
        // Community has no plan to switch it on (1.x `PlanResource` default `false`).
        $this->assertFalse($payload['plan_settings']['wordpress_mcp_enabled']);
    }
}

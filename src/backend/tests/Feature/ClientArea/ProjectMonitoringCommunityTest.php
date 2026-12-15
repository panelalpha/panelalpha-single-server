<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Project monitoring (uptime, incidents, speed and resource history) is
 * Pro and up: the Community panel has none of its routes, so they answer
 * 404 for a project the user can see, and it asks no Engine.
 * The paid answers: edition-pro `ProjectMonitoringApiTest`.
 */
final class ProjectMonitoringCommunityTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_the_monitoring_routes_are_not_offered(): void
    {
        $this->configureEngine();
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake();

        foreach (['uptime', 'incidents', 'speed', 'resources'] as $part) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:88 (new: the monitoring cards of the new CA read these; Community has none)
            $this->actingAs($user)->getJson("/api/projects/{$application->id}/monitoring/{$part}")->assertNotFound();
        }
        Http::assertNothingSent();
    }
}

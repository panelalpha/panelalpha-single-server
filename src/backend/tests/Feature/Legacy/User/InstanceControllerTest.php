<?php

namespace Tests\Feature\Legacy\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's install request: 201 with the install queued.
 */
class InstanceControllerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_create_instance_by_user(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $user = User::factory()->create();
        $application = $this->domainStepProject($user);

        // The CA posts to /instances/install and axios rewrites it to /projects/install in single-server mode.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (POST /instances/install)
        $response = $this->actingAs($user)
            ->postJson('/api/projects/install', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'name' => 'Test Instance',
            ]);

        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153 (response.data.data)
        $response->assertStatus(201)->assertJsonPath('data.id', $application->id)->assertJsonPath('data.async_status.installation', 'in_progress');
        \Illuminate\Support\Facades\Queue::assertPushed(\PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob::class);
        $this->assertSame('Test Instance', $application->fresh()?->site_name);
    }
}

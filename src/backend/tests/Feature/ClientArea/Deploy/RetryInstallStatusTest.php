<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A retried install reads as being installed until WordPress answers, as the
 * first install does: the project was already `active` on the Engine, so the
 * retry answered an active project with no warnings while nothing served.
 */
final class RetryInstallStatusTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_retried_install_is_pending_not_active(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->failedInstall($user);
        // Engine: core/app/Http/Controllers/UserController.php:1176 -> show
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['data' => $this->engineProject(10, 'site1')])]);

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:181
        $this->actingAs($user)->putJson("/api/projects/{$application->id}/retry-install")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:571 (the instance, installing again)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.display_status', 'pending')
            ->assertJsonPath('data.async_status.installation', 'in_progress');

        Queue::assertPushed(InstallWordPressJob::class, 1);
        $this->assertSame('pending', $application->fresh()?->status);
    }

    private function failedInstall(User $user): Application
    {
        $application = $this->domainStepProject($user);
        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'params' => ['url' => 'https://site1.example.com', 'title' => 'Blog', 'admin_user' => 'admin'],
            'error' => 'boom',
        ]);

        return $application;
    }
}

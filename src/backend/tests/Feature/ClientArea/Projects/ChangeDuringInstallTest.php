<?php

namespace Tests\Feature\ClientArea\Projects;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\DeployState;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The WordPress install writes `siteurl`/`home` and the site title from the
 * project as it began, so a domain change or a new site name sent meanwhile
 * would be lost. Both are refused with 409 until the install has finished,
 * as a backup or a copy is.
 */
final class ChangeDuringInstallTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function changesDuringInstall(): array
    {
        return [
            'domain change, project still created' => ['domain', 'pending'],
            'domain change, panel install running' => ['domain', 'install'],
            'site name, project still created' => ['site-name', 'pending'],
            'site name, panel install running' => ['site-name', 'install'],
        ];
    }

    #[DataProvider('changesDuringInstall')]
    public function test_a_change_the_running_install_would_lose_is_refused(string $change, string $state): void
    {
        Http::preventStrayRequests();
        $this->fakeHostResolver();
        $this->fakePinnedProbe();
        $user = User::factory()->create();
        if ($state === 'pending') {
            // The project list reads a pending project's deploys for its install state.
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39 -> index (none listed yet)
            Http::fake(['engine.example.com/api/projects/site1/deploys' => Http::response(['data' => []])]);
        }
        $application = $this->syncedApplication($user, 'site1', $state === 'pending' ? ['status' => 'pending'] : []);
        $application->forceFill(['type' => Application::TYPE_WORDPRESS, 'name' => 'My Project #1'])->save();
        if ($state === 'pending') {
            $application->forceFill(['status' => 'pending'])->save();
        } else {
            WordPressInstall::query()->create(['application_id' => $application->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => [], 'error' => null]);
        }
        // Whatever the Engine is asked answers, so only the guard can refuse; nothing but reads may be sent.
        Http::fake();

        if ($change === 'domain') {
            $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
                ->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => 'renamed.example.com'])
                ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:775 (a refusal naming `domain` shows under the field, the rest in the alert)
                ->assertJsonPath('errors.domain.0', DeployState::INSTALLATION_IN_PROGRESS);
        } else {
            $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
                ->putJson("/api/projects/{$application->id}/wordpress/site-name", ['name' => 'New Title'])
                ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:255 (the error message)
                ->assertJsonPath('errors.name.0', DeployState::INSTALLATION_IN_PROGRESS);
        }

        Http::assertNotSent(static fn ($request): bool => $request->method() !== 'GET');
        $this->assertSame('My Project #1', $application->fresh()?->name);
        $this->assertNotSame('renamed.example.com', $application->fresh()?->domain);
    }
}

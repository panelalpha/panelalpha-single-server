<?php

namespace Tests\Feature\ClientArea\DomainChange;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A change of the main domain runs the domain step's panel-wide check: the
 * Engine only knows its own projects, not one on another server in Multi Server.
 */
final class DomainChangeAvailabilityTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->fakeHostResolver();
        $this->fakePinnedProbe();
    }

    public function test_a_domain_another_project_holds_is_refused_before_the_engine_is_asked(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->otherProject($application, 'taken.example.com');

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:131
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/DetailsView.vue:283 (the 422 error)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/change-domain/domain", ['domain' => 'Taken.example.com'])
            ->assertStatus(422)
            ->assertJsonPath('errors.domain.0', 'Domain is already in use.');

        $this->assertSame('site1.example.com', $application->fresh()?->domain);
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    public function test_a_subdomain_another_project_holds_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->otherProject($application, 'blog.sites.example.net');
        // Engine: core/app/Http/Controllers/SystemController.php:41 -> SystemController::info
        Http::fake(['engine.example.com/api/system/info' => Http::response(['data' => ['sites_base_domain' => 'sites.example.net']])]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:140
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/DetailsView.vue:283 (the 422 error)
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/change-domain/subdomain", ['subdomain' => 'blog', 'domain' => 'sites.example.net'])
            ->assertStatus(422)
            ->assertJsonPath('errors.subdomain.0', 'Domain is already in use.');

        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');
    }

    private function otherProject(Application $application, string $domain): void
    {
        $other = $application->replicate();
        $other->forceFill(['engine_username' => 'site2', 'engine_project_id' => 11, 'domain' => $domain])->save();
    }
}

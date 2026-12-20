<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A name added to an existing project runs the domain step's panel-wide
 * check: each Engine knows only its own projects, so in Multi Server a name
 * another project holds on another server is refused by the panel.
 */
final class AddDomainAvailabilityTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_domain_another_project_holds_is_not_added(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->otherProject($application, 'victim.example.test');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'Victim.example.test', 'type' => 'addon'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the field errors the Domains dialog shows)
            ->assertJsonPath('errors.domain.0', 'Domain is already in use.');

        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/domains'));
    }

    public function test_an_alias_another_project_holds_is_not_added_with_a_new_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->otherProject($application, 'victim.example.test');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.org', 'type' => 'sub', 'aliases' => ['www.victim.example.test']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the field errors the Domains dialog shows)
            ->assertJsonPath('errors.aliases.0', 'Domain alias www.victim.example.test is not available');

        Http::assertNotSent(fn (HttpRequest $request): bool => str_contains($request->url(), '/domains'));
    }

    public function test_an_alias_another_project_holds_is_not_added_to_a_domain(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->otherProject($application, 'victim.example.test');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['aliases' => ['www.site1.example.com', 'victim.example.test']])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the field errors the Domains dialog shows)
            ->assertJsonPath('errors.aliases.0', 'Domain alias victim.example.test is not available');

        Http::assertNotSent(fn (HttpRequest $request): bool => $request->method() === 'PUT');
    }

    public function test_the_projects_own_names_and_free_names_still_go_to_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $this->otherProject($application, 'victim.example.test');
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['aliases' => ['www.site1.example.com', 'free.example.org']])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'blog.site1.example.com', 'type' => 'sub'])
            ->assertOk();
    }

    public function test_a_domain_added_to_one_project_is_in_use_for_another_at_once(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $other = $this->otherProject($application, 'site2.example.com');
        $this->fakeEngineDomains(['shop.example.org' => ['www.shop.example.org']]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.org', 'type' => 'addon'])
            ->assertOk();

        foreach (['shop.example.org', 'www.shop.example.org'] as $taken) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
                ->postJson("/api/server-accounts/{$other->id}/domains", ['domain' => $taken, 'type' => 'addon'])
                ->assertStatus(422)
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the field errors the Domains dialog shows)
                ->assertJsonPath('errors.domain.0', 'Domain is already in use.');
        }
    }

    public function test_an_alias_given_to_a_domain_is_in_use_for_another_project_at_once(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $other = $this->otherProject($application, 'site2.example.com');
        $this->fakeEngineDomains(['site1.example.com' => ['www.site1.example.com', 'promo.example.org']]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:80
            ->putJson("/api/server-accounts/{$application->id}/domains/site1.example.com", ['aliases' => ['www.site1.example.com', 'promo.example.org']])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$other->id}/domains", ['domain' => 'promo.example.org', 'type' => 'addon'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49-53 (the field errors the Domains dialog shows)
            ->assertJsonPath('errors.domain.0', 'Domain is already in use.');
    }

    public function test_a_deleted_domain_is_free_for_another_project_at_once(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $application->forceFill(['engine_payload' => ['domain_names' => ['site1.example.com', 'old.example.org']]])->save();
        $other = $this->otherProject($application, 'site2.example.com');
        $this->fakeEngineDomains([]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/old.example.org")
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$other->id}/domains", ['domain' => 'old.example.org', 'type' => 'addon'])
            ->assertOk();
    }

    /**
     * Both projects' Engine domains; site1 lists its main domain and, once a
     * domain was written, the names given.
     *
     * @param  array<string, list<string>>  $afterWrite  domain => aliases site1 lists after a write
     */
    private function fakeEngineDomains(array $afterWrite): void
    {
        $written = false;
        $row = static fn (string $domain, string $type, array $aliases): array => [
            'domain' => $domain, 'type' => $type, 'details' => ['document_root' => '/home/site1/public_html', 'aliases' => $aliases],
        ];
        $site1 = function (HttpRequest $request) use (&$written, $afterWrite, $row) {
            if ($request->method() !== 'GET') {
                $written = true;

                // Engine: core/app/Http/Controllers/User/DomainController.php:306 -> domains store/update/destroy
                return Http::response(['data' => ['id' => 2]]);
            }
            $rows = [$row('site1.example.com', 'main', ['www.site1.example.com'])];
            foreach ($written ? $afterWrite : [] as $domain => $aliases) {
                $rows = [...array_filter($rows, static fn (array $listed): bool => $listed['domain'] !== $domain), $row($domain, 'addon', $aliases)];
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:69 -> domains index (DomainResource details.aliases)
            return Http::response(['data' => array_values($rows)]);
        };

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:69 -> domains index/store/update/destroy
            'engine.example.com/api/projects/site1/domains*' => $site1,
            // Engine: core/app/Http/Controllers/User/DomainController.php:306 -> domains index/store
            'engine.example.com/api/projects/site2/domains*' => fn (HttpRequest $request) => Http::response(['data' => $request->method() === 'GET' ? [] : ['id' => 3]]),
        ]);
    }

    private function otherProject(Application $application, string $domain): Application
    {
        $other = $application->replicate();
        $other->forceFill([
            'engine_username' => 'site2',
            'engine_project_id' => 11,
            'domain' => $domain,
            'engine_payload' => ['domain_names' => [$domain]],
        ])->save();

        return $other;
    }
}

<?php

namespace Tests\Feature\Legacy\User\ServerAccount;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's server-account domain tests.
 *
 * The Engine has no alias domains (`meta.domain_types` is `[addon, sub]`), so
 * an alias is a 422 on `type` with no Engine call, where 1.x answered 200.
 */
class DomainsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * Fake the Engine's `POST` domain write and the `GET` domain list for one
     * project, so a test can assert both the write and the read.
     *
     * @param  list<array<string, mixed>>  $domains  the `GET /domains` rows
     */
    private function fakeDomains(array $domains): void
    {
        Http::fake(function (Request $request) use ($domains) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/projects/site1/domains')) {
                // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> store, :46 -> list
                return $request->method() === 'GET'
                    ? Http::response(['data' => $domains])
                    // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> store
                    : Http::response(['data' => ['id' => 1]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> list
            return Http::response(['data' => []]);
        });
    }

    public function test_create_addon_domain(): void
    {
        $user = User::factory()->create();
        // The Engine's meta.domain_types says whether addon domains are supported.
        $application = $this->syncedApplication($user);

        $domain = 'shop.example.com';
        $this->fakeDomains([
            ['id' => 1, 'domain' => $domain, 'type' => 'addon', 'details' => ['document_root' => '/shop.example.com/public_html']],
        ]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $response = $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/domains", [
            'domain' => $domain,
            'type' => 'addon',
        ]);

        $response->assertStatus(200);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/projects/site1/domains')
            && $request['domain'] === $domain
            && $request['type'] === 'addon');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->getJson("/api/server-accounts/{$application->id}/domains")
            // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:70
            ->assertOk()
            ->assertJsonPath('data.0.domain', $domain)
            ->assertJsonPath('data.0.type', 'addon')
            // Addon and sub only: no standalone alias.
            ->assertJsonPath('meta.domain_types', ['addon', 'sub']);
    }

    public function test_create_subdomain(): void
    {
        $user = User::factory()->create();
        // The parent is the project's main domain.
        $application = $this->syncedApplication($user);

        $parent = 'site1.example.com';
        $domain = "blog.{$parent}";
        $this->fakeDomains([
            ['id' => 2, 'domain' => $domain, 'type' => 'sub', 'details' => []],
        ]);

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $response = $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/domains", [
            'domain' => $domain,
            'parent_domain' => $parent,
            'type' => 'sub',
        ]);

        $response->assertStatus(200);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/projects/site1/domains')
            && $request['domain'] === $domain
            && $request['parent_domain'] === $parent
            && $request['type'] === 'sub');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:147
            ->getJson("/api/server-accounts/{$application->id}/domains")
            // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:70
            ->assertOk()
            ->assertJsonPath('data.0.domain', $domain)
            ->assertJsonPath('data.0.type', 'sub');
    }

    public function test_create_alias(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        $target = 'site1.example.com';
        $alias = 'alias.example.com';
        // The fixture's sync call; the refused request adds none.
        $sentBeforeCreate = count(Http::recorded());

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $response = $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/domains", [
            'domain' => $alias,
            'target_domain' => $target,
            'type' => 'alias',
        ]);

        // The Engine has no alias domains, so DomainStoreRequest refuses every
        // other type with a 422 on `type` before any Engine call.
        $response->assertStatus(422);
        // CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
        $response->assertExactJson([
            'message' => 'The selected type is invalid.',
            'errors' => ['type' => ['The selected type is invalid.']],
        ]);
        $this->assertCount($sentBeforeCreate, Http::recorded());
    }
}

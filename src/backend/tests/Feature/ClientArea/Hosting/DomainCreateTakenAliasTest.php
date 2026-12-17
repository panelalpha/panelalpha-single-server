<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A new domain with an alias another domain holds is refused naming the
 * alias, as a domain update refuses it, not as if the new domain were taken.
 */
class DomainCreateTakenAliasTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function fakeAliasRefusal(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'POST' && str_ends_with($path, '/projects/site1/domains')) {
                // Engine: core/app/Http/Controllers/User/DomainController.php:683 -> refuseNameProblem (NewDomain::ALIAS_EXISTS)
                return Http::response(['message' => 'Domain already exists.', 'errors' => ['aliases' => ['Domain already exists.']]], 422);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:54 -> index
            return Http::response(['data' => []]);
        });
    }

    public function test_a_taken_alias_is_named_in_the_refusal(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', [
            'domain_names' => ['site1.example.com', 'taken.example.net'],
        ]);
        $this->fakeAliasRefusal();

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/domains", [
            'domain' => 'fresh.example.org',
            'type' => 'addon',
            'aliases' => ['taken.example.net'],
        ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
            ->assertJsonPath('message', 'Domain alias taken.example.net is not available')
            // CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
            ->assertJsonPath('errors.aliases.0', 'Domain alias taken.example.net is not available');
    }

    public function test_the_engines_text_stays_when_no_alias_is_known_to_be_in_use(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        $this->fakeAliasRefusal();

        // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
        $this->actingAs($user)->postJson("/api/server-accounts/{$application->id}/domains", [
            'domain' => 'fresh.example.org',
            'type' => 'addon',
            'aliases' => ['elsewhere.example.net'],
        ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:388
            ->assertJsonPath('errors.aliases.0', 'Domain already exists.');
    }
}

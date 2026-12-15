<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The Client Area's installed-certificate read refuses a domain that is not
 * the project's on the `domain` field, as the detected-certificate read does:
 * a list-shaped `errors` cannot be attached to a field.
 */
final class InstalledCertificateDomainRefusalTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_domain_that_is_not_the_projects_is_refused_on_the_domain_field(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
        Http::fake(['engine.example.com/api/projects/site1/domains' => Http::response(['data' => [
            ['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []],
        ]])]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/ssl/ssl-certificates.api.ts:65
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/installed?domain=foreign.example.com")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406 (field errors by name)
            ->assertJsonPath('message', 'Invalid domain')
            // CA reads: src/frontend/client-area/src/entities/ssl/ui/SslEditModal.vue:406 (field errors by name)
            ->assertJsonPath('errors', ['domain' => ['Invalid domain']]);

        Http::assertNotSent(static fn (HttpRequest $request): bool => str_contains($request->url(), 'installed-ssl-cert'));
    }
}

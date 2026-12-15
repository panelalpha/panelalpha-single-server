<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A certificate the panel detected comes back in the project list with the
 * time it was checked, so the Client Area's cache window holds it instead of
 * asking `ssl/certificate/detected` once per row.
 */
class DetectedCertificateInListTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_detected_certificate_is_carried_in_the_project_list_with_its_check_time(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:140 -> ssl-check
            'engine.example.com/api/projects/site1/domains/site1.example.com/ssl-check' => Http::response(['data' => $this->engineSslCheck()]),
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            'engine.example.com/api/projects/site1/domains' => Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []]]]),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
            'engine.example.com/api/projects/*/deploys*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-ssl.api.ts:11
            ->getJson("/api/server-accounts/{$application->id}/ssl/certificate/detected?domain=site1.example.com")
            ->assertOk();

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $list = $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/ui/dns-ssl-status.ts:39
            ->assertJsonPath('data.0.domain_ssl_details.detected_ssl_cert.issuer_name', "Let's Encrypt");

        $checked = $list->json('data.0.domain_ssl_details.detected_ssl_cert_checked_time');
        $this->assertIsInt($checked);
        $this->assertEqualsWithDelta(now()->getTimestamp(), $checked, 60);
    }
}

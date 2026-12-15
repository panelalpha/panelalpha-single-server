<?php

namespace Tests\Feature\EngineClient;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineProject;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `requestSslCert()` can ask the Engine for its plan only (`dry_run`), so the
 * panel learns if a name can get a certificate without issuing one.
 */
final class DomainsApiSslDryRunTest extends TestCase
{
    use EngineFixtures;

    private function api(): DomainsApi
    {
        return new DomainsApi(new EngineClient(new EngineConnection(EngineConnection::DEFAULT_ID, self::ENGINE, '1|test-token')));
    }

    public function test_a_dry_run_sends_dry_run_true_and_returns_the_plan(): void
    {
        // Engine: core/app/Lib/Ssl/ProjectCertificate.php:90-102 -> dry_run returns a plan with ineligible_reason
        Http::fake(['engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['ineligible_reason' => 'Shared zone names get no certificate']])]);

        $plan = $this->api()->requestSslCert(new EngineProject(EngineConnection::DEFAULT_ID, 'site1'), 'site1.example.com', true);

        $this->assertSame('Shared zone names get no certificate', $plan['ineligible_reason']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::ENGINE.'/projects/site1/domains/site1.example.com/request-ssl-cert'
            && $request->data() === ['dry_run' => true]);
    }

    public function test_a_normal_call_sends_no_body(): void
    {
        // Engine: core/app/Http/Controllers/User/DomainController.php:528-534 -> no dry_run: ProjectCertificate::request(), {data: status}
        Http::fake(['engine.example.com/api/projects/site1/domains/site1.example.com/request-ssl-cert' => Http::response(['data' => ['domain' => 'site1.example.com']])]);

        $this->api()->requestSslCert(new EngineProject(EngineConnection::DEFAULT_ID, 'site1'), 'site1.example.com');

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && $request->data() === []);
    }
}

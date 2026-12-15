<?php

namespace Tests\Feature\Legacy\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The 1.x panel's domain tests.
 *
 * `POST /services/{id}/domains` is the onboarding domain step, asynchronous on
 * the Engine, so it answers 202 + `{id, domain}` where 1.x answered 201 with a
 * `DomainResource`. The CA reads only `id` and an optional `domain_zone`
 * (OnboardingModalWrapper.vue:1575, OnboardingDomainInstantVerificationModal.vue:187),
 * and axios treats 201 and 202 alike.
 */
class DomainControllerTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_create_domain(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();

        $domain = 'shop.example.com';

        // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync
        Http::fake([
            'engine.example.com/api/projects' => Http::response([
                'data' => ['id' => 55, 'username' => 'shop'],
            ], 202),
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll (the API read below)
            'engine.example.com/api/projects/all*' => Http::response(['data' => [
                $this->engineProject(55, 'shop', ['domain' => $domain]),
            ]]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $response = $this->actingAs($user)
            ->postJson('/api/services/'.VirtualService::ID.'/domains', [
                'domain' => $domain,
            ]);

        // 202 + `{id, domain}` and the project's `username`, which an API caller
        // names the new project by (ServiceDomainPresenter); see the class docblock.
        $response->assertStatus(202);
        $id = $response->json('data.id');
        $this->assertIsInt($id);
        // CA reads: src/frontend/client-area/src/views/onboarding/import-advanced.ts:29
        $response->assertExactJson(['data' => ['id' => $id, 'domain' => $domain, 'username' => $response->json('data.username')]]);
        $this->assertNotSame('', $response->json('data.username'));

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:124
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163
        $this->actingAs($user)
            ->getJson('/api/services/'.VirtualService::ID.'/domains')
            ->assertOk()
            ->assertJsonPath('data.0.domain', $domain);
    }

    public function test_verify_domain(): void
    {
        $user = User::factory()->create();

        // The check never reaches the Engine for a fresh valid name;
        // the fake keeps the test hermetic anyway.
        Http::fake();

        $domain = 'verify.example.com';

        // CA: src/frontend/client-area/src/entities/domain/domain-verification.api.ts:13
        $response = $this->actingAs($user)
            ->getJson('/api/services/'.VirtualService::ID.'/domains/verify?domain='.$domain);

        $response->assertOk();
        // CA reads: src/frontend/client-area/src/views/onboarding/install-sequence.ts:56
        $response->assertJsonStructure([
            'verification_allowed',
            'verification_required',
            'verification_record',
        ]);
        // Single-server has no external DNS transfer, so no record is needed.
        // CA reads: src/frontend/client-area/src/entities/domain/domain-verification.api.ts:6
        $response->assertJson(['verification_allowed' => false]);
    }

    public function test_verify_wp_cloud_domain(): void
    {
        $this->markTestSkipped('Legacy N/A: WP Cloud servers do not exist in the single-server build');
    }

    public function test_verify_wp_cloud_domain_restricted(): void
    {
        $this->markTestSkipped('Legacy N/A: WP Cloud servers do not exist in the single-server build');
    }
}

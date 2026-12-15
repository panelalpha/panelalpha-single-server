<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The onboarding domain step lower-cases the domain on input, so the answer,
 * the stored row and the Engine create use one form.
 */
class ServiceDomainLowerCaseTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_mixed_case_domain_is_answered_stored_and_sent_lower_case(): void
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll; :300 -> projects storeAsync
        Http::fake([
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'shop']], 202),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:163
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['domain' => 'Shop.EXAMPLE.com'])
            ->assertStatus(202)
            ->assertJsonPath('data.domain', 'shop.example.com');

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && $request['domain'] === 'shop.example.com');

        $this->assertSame('shop.example.com', Application::query()->where('engine_username', 'shop')->sole()->domain);
    }
}

<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * "Do Not Order an SSL Certificate" (`no_ssl`) skips the certificate order
 * only. The Engine's `no_ssl` turns SSL off for good, so it is not sent.
 */
class DomainWithoutSslOrderTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_no_ssl_is_not_sent_to_the_engine_and_the_domain_is_created_without_an_order(): void
    {
        Event::fake([ProjectDomainCreated::class]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'POST') {
                // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
                return Http::response(['data' => ['id' => 2]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []]]]);
        });

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'nossl.example.com', 'type' => 'addon', 'no_ssl' => true])
            ->assertOk();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request['domain'] === 'nossl.example.com'
            && ! array_key_exists('no_ssl', $request->data())
            && ! array_key_exists('ssl_disabled', $request->data()));
        Event::assertDispatched(ProjectDomainCreated::class, fn (ProjectDomainCreated $event): bool => $event->domain === 'nossl.example.com'
            && $event->orderSsl === false);
    }

    public function test_a_domain_added_without_the_box_is_created_with_an_order(): void
    {
        Event::fake([ProjectDomainCreated::class]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'POST') {
                // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
                return Http::response(['data' => ['id' => 2]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> domains list
            return Http::response(['data' => [['id' => 1, 'domain' => 'site1.example.com', 'type' => 'main', 'details' => []]]]);
        });

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'ssl.example.com', 'type' => 'addon', 'no_ssl' => false])
            ->assertOk();

        Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST'
            && $request['domain'] === 'ssl.example.com'
            && ! array_key_exists('no_ssl', $request->data()));
        Event::assertDispatched(ProjectDomainCreated::class, fn (ProjectDomainCreated $event): bool => $event->domain === 'ssl.example.com'
            && $event->orderSsl);
    }
}

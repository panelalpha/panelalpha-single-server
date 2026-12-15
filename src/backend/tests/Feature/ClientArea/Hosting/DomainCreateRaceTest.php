<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * While one add of a name runs, another of the same name (a double click) is refused with a 409 and never
 * reaches the Engine, whose duplicate check would let both through.
 */
class DomainCreateRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_an_add_of_a_domain_that_is_being_added_is_a_409_and_reaches_no_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1');
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        // The first add of the name holds this while it runs.
        $running = Cache::lock('domains:create:'.$application->id.':'.sha1('shop.example.com'), 300);
        $this->assertTrue($running->get());

        $second = $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'Shop.example.com', 'type' => 'addon']);
        $second->assertStatus(409);
        $this->assertSame(['This domain is already being added. Wait until that finishes.'], $second->json('errors.domain'));
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/domains'));

        $running->release();
    }
}

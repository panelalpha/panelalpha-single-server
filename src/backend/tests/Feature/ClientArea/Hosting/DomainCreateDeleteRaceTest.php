<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A delete while a create of the same add-on domain runs answers 409, never
 * "not found" for a domain that is being added.
 */
final class DomainCreateDeleteRaceTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const DOMAIN = 'shop.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        // The edition's DNS, webhook and PHP hooks of a domain are not this race.
        Event::fake([ProjectDomainCreated::class, ProjectDomainDeleted::class]);
    }

    private function application(User $user): Application
    {
        return $this->syncedApplication($user, 'site1');
    }

    private static function isDelete(HttpRequest $request): bool
    {
        return $request->method() === 'DELETE';
    }

    public function test_a_delete_while_the_create_runs_answers_409_and_reaches_no_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $refusal = null;

        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update/destroy
        Http::fake(function (HttpRequest $request) use ($application, &$refusal) {
            if ($request->method() === 'POST') {
                // The delete arrives while the Engine adds the domain.
                try {
                    app(ServerAccountService::class)->deleteDomain($application, self::DOMAIN);
                } catch (EngineRequestException $e) {
                    $refusal = $e;
                }

                // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store, the domain added
                return Http::response(['data' => ['id' => 2]]);
            }

            // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains destroy, not listed yet
            return Http::response(['message' => 'Domain not found'], 404);
        });

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => self::DOMAIN, 'type' => 'addon'])
            ->assertOk();

        $this->assertInstanceOf(EngineRequestException::class, $refusal);
        $this->assertSame(409, $refusal->engineStatus);
        $this->assertSame(ServerAccountService::DOMAIN_BEING_CREATED, $refusal->getMessage());
        Http::assertNotSent(self::isDelete(...));
    }

    public function test_the_delete_answer_names_the_running_create(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $create = ServerAccountService::domainCreateLock($application, self::DOMAIN);
        $this->assertTrue($create->get());
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update/destroy
        Http::fake(['engine.example.com/api/projects/site1/domains/*' => Http::response(['message' => 'Domain not found'], 404)]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/".self::DOMAIN)
            ->assertStatus(409)
            // CA reads: src/frontend/client-area/src/views/hosting/domains/use-domain-actions.ts:58
            ->assertJsonPath('message', ServerAccountService::DOMAIN_BEING_CREATED);

        Http::assertNotSent(self::isDelete(...));
        $create->release();
    }

    public function test_a_create_that_starts_while_the_engine_looks_turns_the_404_into_409(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update/destroy
        Http::fake(function () use ($application) {
            // The create takes the name while the Engine looks for the domain to delete.
            ServerAccountService::domainCreateLock($application, self::DOMAIN)->get();

            // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains destroy, not listed yet
            return Http::response(['message' => 'Domain not found'], 404);
        });

        try {
            app(ServerAccountService::class)->deleteDomain($application, self::DOMAIN);
            $this->fail('The delete answered success.');
        } catch (EngineRequestException $e) {
            $this->assertSame(409, $e->engineStatus);
            $this->assertSame(ServerAccountService::DOMAIN_BEING_CREATED, $e->getMessage());
        }
    }

    public function test_a_delete_of_an_unknown_domain_still_answers_not_found(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update/destroy
        Http::fake(['engine.example.com/api/projects/site1/domains/*' => Http::response(['message' => 'Domain not found'], 404)]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/".self::DOMAIN)
            ->assertNotFound();
    }

    public function test_a_finished_create_lets_the_delete_through(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // Engine: core/app/Http/Controllers/User/DomainController.php:249 -> domains store/update/destroy
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 2]])]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => self::DOMAIN, 'type' => 'addon'])
            ->assertOk();
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:85
            ->deleteJson("/api/server-accounts/{$application->id}/domains/".self::DOMAIN)
            ->assertOk();

        Http::assertSent(self::isDelete(...));
    }
}

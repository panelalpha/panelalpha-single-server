<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\TestCase;

/**
 * `RefuseInactiveServiceWrites` on the Client Area routes, with a gate that
 * refuses (Community binds none that does; a paid edition binds the service's
 * status and tests it with its own services):
 *
 * - a write names its project by any of `{application}`, `{instanceId}` and
 *   `{accountId}` (the container actions), each resolved for the user;
 * - a write on a service's own hosting (`{service}`) asks the gate for the
 *   service, except the routes the middleware keeps open;
 * - reads and a project that is not the user's are left to the route.
 */
final class InactiveServiceWritesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private User $user;

    private Application $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->site = $this->syncedApplication($this->user);
    }

    public function test_the_container_actions_name_the_project_by_account_id(): void
    {
        $this->refuse(projects: [$this->site->id]);
        $service = VirtualService::ID;

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
        // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (the CA shows the refusal's `message`)
        $this->actingAs($this->user)->postJson("/api/services/{$service}/containers/{$this->site->id}/action", ['action' => 'restart'])
            ->assertForbidden()
            ->assertJsonPath('message', ServiceStatusGate::SUSPENDED);
        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:105
        // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (the CA shows the refusal's `message`)
        $this->actingAs($this->user)->postJson("/api/services/{$service}/containers/{$this->site->id}/web/action", ['action' => 'restart'])
            ->assertForbidden()
            ->assertJsonPath('message', ServiceStatusGate::SUSPENDED);
        // CA: src/frontend/client-area/src/entities/project/instance-logs.api.ts:48 (`GET /projects/{id}/logs`)
        $this->actingAs($this->user)->getJson("/api/projects/{$this->site->id}/logs")->assertOk();

        $this->assertNoEngineWrite();
    }

    public function test_a_services_own_hosting_writes_ask_the_gate_for_the_service(): void
    {
        $this->refuse(services: [VirtualService::ID]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:119
        // CA reads: src/frontend/client-area/src/views/hosting/containers/ContainersView.vue:1096 (the CA shows the refusal's `message`)
        $this->actingAs($this->user)->postJson('/api/services/'.VirtualService::ID.'/proxy-rules', [
            'transport' => 'http', 'listen_port' => 8080, 'server_name' => 'site1.example.com',
            'username' => 'site1', 'upstream_host' => 'site1', 'upstream_port' => 80,
        ])->assertForbidden()->assertJsonPath('message', ServiceStatusGate::SUSPENDED);
        $this->assertNoEngineWrite();

        // The onboarding domain step is kept open: the create answers for the service itself.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:150
        $step = $this->actingAs($this->user)->postJson('/api/services/'.VirtualService::ID.'/domains', []);
        $this->assertNotSame(ServiceStatusGate::SUSPENDED, $step->json('message'));
    }

    public function test_installing_wordpress_on_a_project_of_a_refused_service_answers_the_refusal(): void
    {
        $this->refuse(services: [VirtualService::ID]);

        // The install names its project in the body (`domain_id`), not in the route.
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:171 (+ OnboardingStandardFormModal.vue:713-730)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63 (the CA shows the refusal's `message`)
        $this->actingAs($this->user)->postJson('/api/projects/install', [
            'service_id' => VirtualService::ID,
            'domain_id' => $this->site->id,
            'install_method' => 'simple',
        ])->assertForbidden()->assertJsonPath('message', ServiceStatusGate::SUSPENDED);

        $this->assertNoEngineWrite();
    }

    /**
     * The files onboarding names its project in the query or body (`domain_id`), not in the route, so the
     * service status middleware does not see it.
     */
    public function test_uploading_and_deploying_into_a_project_of_a_refused_service_answers_the_refusal(): void
    {
        $this->refuse(services: [VirtualService::ID]);

        foreach (['projects', 'instances'] as $prefix) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:492
            $upload = $this->actingAs($this->user)->call(
                'POST',
                "/api/{$prefix}/upload-files?service_id=".VirtualService::ID."&domain_id={$this->site->id}&filename=site.zip",
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/zip'],
                "PK\x03\x04ZIP-BYTES",
            );
            $upload->assertForbidden();
            $this->assertSame('Service suspended', $upload->json('message'), "{$prefix}/upload-files");

            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            $deploy = $this->actingAs($this->user)->postJson("/api/{$prefix}/deploy", [
                'service_id' => VirtualService::ID,
                'domain_id' => $this->site->id,
                'source_type' => 'files',
                'remote_filepath' => ['project/.panelalpha-upload/site.zip'],
            ]);
            $deploy->assertForbidden();
            $this->assertSame('Service suspended', $deploy->json('message'), "{$prefix}/deploy");
        }

        $this->assertNoEngineWrite();
    }

    /**
     * A project whose install failed serves nothing and holds nothing of the
     * service: its owner may remove it while the service is suspended, as a
     * failed staging copy. Any other project of the service stays refused.
     */
    public function test_a_failed_project_of_a_refused_service_can_be_deleted(): void
    {
        // A staging copy whose install failed: the server never made it.
        $failed = Application::query()->create([
            'engine_id' => $this->site->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $this->site->id,
            'staging_create_failed_at' => now(),
        ]);
        $this->refuse(projects: [$this->site->id, $failed->id]);
        // Engine: core/app/Http/Controllers/UserController.php:1310 -> UserController::show (404: the project is not on the server)
        Http::fake(['engine.example.com/api/projects/site1-staging' => Http::response(null, 404)]);

        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:577 (a 2xx is the delete done)
        $this->actingAs($this->user)->deleteJson("/api/projects/{$failed->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();
        $this->assertDatabaseMissing('applications', ['id' => $failed->id]);

        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:577 (the CA shows the refusal's `message`)
        $this->actingAs($this->user)->deleteJson("/api/projects/{$this->site->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertForbidden()
            ->assertJsonPath('message', ServiceStatusGate::SUSPENDED);
        $this->assertDatabaseHas('applications', ['id' => $this->site->id]);
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'DELETE');
    }

    public function test_a_project_that_is_not_the_users_is_left_to_the_route(): void
    {
        $this->refuse(projects: [$this->site->id]);
        $stranger = User::factory()->create();
        $this->bindMultiUserEdition([]);

        // CA: src/frontend/client-area/src/views/hosting/containers/containers.api.ts:100
        $answer = $this->actingAs($stranger)->postJson('/api/services/'.VirtualService::ID.'/containers/'.$this->site->id.'/action', ['action' => 'restart']);
        $this->assertNotSame(ServiceStatusGate::SUSPENDED, $answer->json('message'));
    }

    /**
     * @param  list<int>  $projects  the projects whose service is refused
     * @param  list<int>  $services  the services refused
     */
    private function refuse(array $projects = [], array $services = []): void
    {
        $this->app->instance(ServiceStatusGate::class, new class($projects, $services) implements ServiceStatusGate
        {
            /**
             * @param  list<int>  $projects
             * @param  list<int>  $services
             */
            public function __construct(private readonly array $projects, private readonly array $services) {}

            public function projectRefusal(Application $application): ?string
            {
                return in_array($application->id, $this->projects, true) ? self::SUSPENDED : null;
            }

            public function serviceRefusal(Authenticatable $user, int $serviceId): ?string
            {
                return in_array($serviceId, $this->services, true) ? self::SUSPENDED : null;
            }
        });
    }

    private function assertNoEngineWrite(): void
    {
        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() !== 'GET');
    }
}

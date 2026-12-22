<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\ClientArea\Access\CommunityOwnerApiPolicy;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Jobs\Application\WatchCopyJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * POST /projects/{id}/copy (old CopyInstanceController::store).
 *
 * Contract:
 * - CA: `Api.post('/instances/{id}/copy', {service_id, ...user_configurable_options})`
 *   and ignores the body (`packages/client-area/src/views/instance/advanced/CopyInstance.vue:235`);
 *   it waits for `user.instance.installation_finished|failed` with the new
 *   instance (`packages/client-area/src/apis/Auth.js:373,378`).
 * - Engine: the copy is a create with a `project` source (`POST /projects`,
 *   202 + `CopyProject` task, Engine 2.3.0), made through the edition's
 *   provisioner into the user's service and followed by `WatchCopyJob`. The
 *   pre-2.3.0 synchronous clone (`POST projects/{u}/clone`) is not used: it
 *   made a copy no service owned.
 */
class ProjectCopyTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * Copy Project is a paid-panel route: the Community panel refuses it. The rest of this suite tests
     * the Engine/queue contract that the paid editions keep, so it runs as a
     * non-Community panel; {@see test_copy_is_refused_on_the_community_panel} restores the
     * Community answer.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(CommunityPanel::class, new class implements CommunityPanel
        {
            public function active(): bool
            {
                return false;
            }
        });
    }

    private function source(User $user, bool $custom = true): Application
    {
        $this->configureEngine();
        // An Engine 2.3.0: it copies a project as a create with a `project` source.
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), ['features' => [EngineFeatures::PROJECT_SOURCE]]);
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $source = Application::query()->where('engine_username', 'site1')->firstOrFail();

        if ($custom) {
            $source->update(['type' => Application::TYPE_CUSTOM]);
        }

        return $source;
    }

    private function fakeCopy(): void
    {
        Http::fake([
            // Engine: core/app/Lib/Project/ProjectCopier.php:50 -> queue (202 + CopyProject task)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 77,
                'username' => 'site1copy',
                'status' => 'queued',
                'job_type' => 'App\\Jobs\\CopyProject',
                'details' => ['domain' => 'site1copy.example.com', 'action' => 'copy', 'source_type' => 'project', 'from' => 'site1', 'copy_databases' => true],
            ]], 202),
        ]);
    }

    public function test_copy_creates_the_copy_and_watches_its_task(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);

        Queue::fake();
        $this->fakeCopy();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertStatus(202)
        // CA reads: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
            ->assertJson(['success' => true]);

        // The copy databases go with it, as the old clone's did.
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects')
            && $request->data() === ['source' => ['type' => 'project', 'from' => 'site1', 'copy_databases' => true]]);
        Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/clone'));
        Queue::assertPushed(WatchCopyJob::class, fn (WatchCopyJob $job) => $job->sourceId === $source->id && $job->copyUsername === 'site1copy' && $job->taskId === 77);
        $this->assertSame('pending', Application::query()->where('engine_username', 'site1copy')->value('status'));
    }

    /**
     * A source whose Engine create or panel WordPress install still runs is not copied (the copy would come up
     * `running_with_errors`). The refusal is Create Staging's, before any Engine call.
     */
    public function test_a_project_still_being_prepared_or_installed_is_not_copied(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);

        Queue::fake();
        $this->fakeCopy();

        $source->update(['status' => 'pending']);
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
        $this->actingAs($user)
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (the copy failure alert)
            ->assertJson(['message' => EngineText::STILL_PREPARING]);

        $source->update(['status' => 'active']);
        WordPressInstall::query()->create(['application_id' => $source->id, 'status' => WordPressInstall::IN_PROGRESS, 'params' => []]);
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
        $this->actingAs($user)
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (the copy failure alert)
            ->assertJson(['message' => DeployState::INSTALLATION_IN_PROGRESS]);

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'));
        Queue::assertNotPushed(WatchCopyJob::class);
        $this->assertSame(1, Application::query()->count());
    }

    public function test_copy_is_refused_on_the_community_panel(): void
    {
        $this->app->instance(CommunityPanel::class, new class implements CommunityPanel
        {
            public function active(): bool
            {
                return true;
            }
        });

        $user = User::factory()->create();
        $source = $this->source($user);

        Queue::fake();

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
        $this->actingAs($user)
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertStatus(403)
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43 (the copy failure alert)
            ->assertJson(['message' => 'Copying a project is not available in Single Server Community.']);

        Queue::assertNotPushed(WatchCopyJob::class);
    }

    /**
     * The project payload's `plan_settings.copy_instance_allowed`
     * (a paid plan's `other.allow_copy_instances_to_other_plans`, off when the
     * plan leaves it unset; on where there are no plans) is what the Client
     * Area shows Copy Project on; the Community panel, which refuses the copy,
     * says `false`.
     */
    public function test_the_project_payload_offers_copy_except_on_the_community_panel(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson("/api/projects/{$source->id}")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/ui/ProjectLimitsModal.vue:177 (instance.plan_settings.copy_instance_allowed)
            ->assertJsonPath('data.plan_settings.copy_instance_allowed', true);

        $this->app->instance(CommunityPanel::class, new class implements CommunityPanel
        {
            public function active(): bool
            {
                return true;
            }
        });

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        $this->actingAs($user)->getJson("/api/projects/{$source->id}")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/ui/ProjectLimitsModal.vue:177 (instance.plan_settings.copy_instance_allowed)
            ->assertJsonPath('data.plan_settings.copy_instance_allowed', false);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/InstanceItemMenu.vue:201 (instance.plan_settings.copy_instance_allowed)
            ->assertJsonPath('data.0.plan_settings.copy_instance_allowed', false);
    }

    public function test_copy_without_a_service_takes_the_users_only_one(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);

        Queue::fake();
        $this->fakeCopy();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45 (a client that names no service; new in v1)
            ->postJson("/api/projects/{$source->id}/copy", [])
            ->assertStatus(202);

        Queue::assertPushed(WatchCopyJob::class);
    }

    public function test_copy_rejects_an_unknown_service_id(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);

        Queue::fake();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 999])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:43
            ->assertJsonValidationErrors(['service_id']);

        Queue::assertNotPushed(WatchCopyJob::class);
    }

    public function test_copy_refuses_a_name_or_domain_it_would_drop(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);

        Queue::fake();
        $this->fakeCopy();

        // The copy is auto-named, so a name or a domain is refused rather than silently dropped.
        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45 (new: an API client that sends `name` and `domain`; the CA sends neither)
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1, 'name' => '../../etc/passwd', 'domain' => 'taken.example.com'])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:336 (the copy failure alert lists the errors)
            ->assertJsonValidationErrors([
                'name' => 'A copy cannot be given a name: it is named after the project it copies.',
                'domain' => 'A copy cannot be given a domain: it keeps the project\'s domain or gets a copied-NNNN one. Change the domain once the copy is ready.',
            ]);

        Queue::assertNotPushed(WatchCopyJob::class);
    }

    /** The limited key could neither reach nor delete the project it made. */
    public function test_a_key_limited_to_some_projects_makes_no_copy(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);
        $this->app['auth']->forgetGuards();
        $this->app->instance(UserApiPolicy::class, new CommunityOwnerApiPolicy(new class implements CommunityPanel
        {
            public function active(): bool
            {
                return true;
            }
        }));
        $key = app(UserApiTokens::class)->create($user, UserApiKind::REST, 'limited', null, null, ['site1']);
        Queue::fake();
        $this->fakeCopy();

        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45 (new: a REST client calls the same route with its key)
        $this->withToken((string) $key['plain_text_token'])->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertForbidden()
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:71 (new: a REST client reads the refusal)
            ->assertJsonPath('message', 'This key is limited to some projects, so it may not call project_copy.');

        Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'POST');
        $this->assertSame(1, Application::query()->count());
    }

    public function test_copy_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
        $this->postJson('/api/projects/1/copy', ['service_id' => 1])->assertUnauthorized();
    }

    /**
     * Since Engine 2.2.0 the copy points a copied WordPress at its own database and host, and the Engine reads `wp-config.php` itself, so an undetected
     * source is copied too.
     *
     * @return array<string, array{?string}>
     */
    public static function kindsTheEngineNowCopies(): array
    {
        return [
            'classic WordPress' => [Application::TYPE_WORDPRESS],
            'undetected' => [null],
        ];
    }

    #[DataProvider('kindsTheEngineNowCopies')]
    public function test_copy_is_made_for_every_project_kind(?string $type): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);
        $source->update(['type' => $type]);

        Queue::fake();
        $this->fakeCopy();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertStatus(202);

        Queue::assertPushed(WatchCopyJob::class, fn (WatchCopyJob $job) => $job->sourceId === $source->id);
    }

    public function test_container_wordpress_is_copied_too(): void
    {
        $user = User::factory()->create();
        $source = $this->source($user);
        $source->update(['type' => Application::TYPE_WORDPRESS, 'engine_payload' => ['details' => ['template' => 'dind']]]);

        Queue::fake();
        $this->fakeCopy();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-actions.api.ts:45
            ->postJson("/api/projects/{$source->id}/copy", ['service_id' => 1])
            ->assertStatus(202);

        Queue::assertPushed(WatchCopyJob::class);
    }
}

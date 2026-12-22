<?php

namespace Tests\Feature\ClientArea\Import;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\EnginePrimaryDomainSwitch;
use PanelAlpha\ClientArea\Jobs\WordPress\StartWordPressImportJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Projects\DeployState;
use PanelAlpha\ClientArea\Projects\DomainChangeService;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A WordPress import fills only the empty project its own domain step made: a
 * failed import's Cancel Migration deletes its project, so a live project must
 * never become one. An import and Change Domain of one project take turns.
 */
final class ImportTargetProjectTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const SITE = 'https://www.blog.example.org';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeHostResolver(['www.blog.example.org' => [TestNetwork::public(20)]]);
    }

    public function test_an_existing_project_the_import_did_not_make_is_refused(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'blogexampl', ['domain' => 'blog.example.org']);
        $siteName = $application->site_name;
        $this->fakeDocumentRoot(['index.html']);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
            ->postJson('/api/projects/import/import', $this->importBody($application))
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath('errors.0.0', WordPressImportService::NOT_NEW_PROJECT);

        $this->assertSame(0, WordPressImport::query()->count());
        $this->assertSame($siteName, $application->fresh()?->site_name);
        Queue::assertNotPushed(StartWordPressImportJob::class);
    }

    public function test_the_import_domain_steps_project_with_a_site_in_it_is_refused(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->importDomainStep($user);
        $this->fakeDocumentRoot(['index.php', 'wp-config.php']);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
            ->postJson('/api/projects/import/import', $this->importBody($application))
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath('errors.0.0', WordPressImportService::NOT_NEW_PROJECT);

        $this->assertSame(0, WordPressImport::query()->count());
    }

    public function test_the_import_domain_steps_empty_project_takes_the_import(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->importDomainStep($user);
        $this->fakeDocumentRoot(['index.html']);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
            ->postJson('/api/projects/import/import', $this->importBody($application))
            ->assertCreated()
        // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:153
            ->assertJsonPath('data.id', $application->id);

        Queue::assertPushed(StartWordPressImportJob::class);
    }

    public function test_an_import_is_refused_while_the_projects_domain_is_being_changed(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->importDomainStep($user);
        $this->fakeDocumentRoot(['index.html']);
        $rename = Cache::lock(EnginePrimaryDomainSwitch::lockKey($application->id), 60);
        $this->assertTrue($rename->get());

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:376
            ->postJson('/api/projects/import/import', $this->importBody($application))
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonPath('errors.domain_id.0', EnginePrimaryDomainSwitch::BUSY_REFUSAL);

        $this->assertSame(0, WordPressImport::query()->count());
        Queue::assertNotPushed(StartWordPressImportJob::class);
        $rename->release();
    }

    /**
     * The rename checks again under its lock: an import recorded after the
     * request's first check is found there, before the Engine is asked.
     */
    public function test_a_domain_change_finds_an_import_recorded_after_its_first_check(): void
    {
        $user = User::factory()->create();
        $application = $this->importDomainStep($user);
        $sent = count(Http::recorded());
        WordPressImport::query()->create([
            'application_id' => $application->id,
            'method' => WordPressImport::METHOD_WP_ADMIN,
            'source_url' => self::SITE,
            'status' => WordPressImport::STARTING,
        ]);

        try {
            app(DomainChangeService::class)->changeDomain($application, 'new.example.org');
            $this->fail('The rename went on while the import was starting.');
        } catch (ValidationException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame([DeployState::INSTALLATION_IN_PROGRESS], $e->errors()['domain']);
        }

        $this->assertCount($sent, Http::recorded());
        $this->assertSame('blog.example.org', $application->fresh()?->domain);
    }

    /** The classic project the import's domain step made for the site. */
    private function importDomainStep(User $user): Application
    {
        $this->configureEngine();
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => ['id' => 55, 'username' => 'blogexampl', 'details' => ['username' => 'blogexampl', 'domain' => 'blog.example.org']]], 202),
        ]);

        $id = $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:356
            ->postJson('/api/projects/import/domain', ['service_id' => VirtualService::ID, 'url' => self::SITE])
            ->assertOk()
            ->json('data.id');

        $application = Application::query()->findOrFail($id);
        $application->forceFill(['status' => 'active'])->save();

        return $application;
    }

    /**
     * @param  list<string>  $names  what the main domain's document root holds
     */
    private function fakeDocumentRoot(array $names): void
    {
        $entries = array_map(fn (string $name): array => ['name' => $name, 'path' => "/blog.example.org/public_html/{$name}", 'type' => 'file', 'size' => 10], $names);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46 -> DomainCollection (the main domain's document root)
            'engine.example.com/api/projects/blogexampl/domains' => Http::response(['data' => [
                ['id' => 1, 'domain' => 'blog.example.org', 'type' => 'main', 'details' => ['document_root' => '/blog.example.org/public_html']],
            ]]),
            // Engine: core/app/Http/Controllers/User/FileController.php:599 -> files/list, {data:[FileEntry], meta:{path,truncated,total}}
            'engine.example.com/api/projects/blogexampl/files/list*' => Http::response(['data' => $entries, 'meta' => ['path' => '/blog.example.org/public_html', 'truncated' => false, 'total' => count($entries)]]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function importBody(Application $application): array
    {
        // CA: src/frontend/client-area/src/views/onboarding/import-simple.ts:70-78
        return [
            'type' => 'plugin',
            'service_id' => VirtualService::ID,
            'domain_id' => $application->id,
            'url' => self::SITE,
            'login_url' => self::SITE.'/wp-login.php',
            'username' => 'admin',
            'password' => 'Secret-pass-1',
            'using_admin_login_credentials' => true,
            'shared_access' => [],
        ];
    }
}

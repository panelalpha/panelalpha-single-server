<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Contracts\WordPressBlacklist;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\NoWordPressBlacklist;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The plugins and themes a plan forbids, through the `WordPressBlacklist`
 * seam: the old panel's Control Panel Connector refused them on the site
 * (packages/api/resources/connectors/wordpress/src/controlpanel-connector/src/
 * Blacklist.php) and its plugin list marked them (old
 * `PluginCollection::fromRemoteApp` :25-50). Community binds no blacklist;
 * the paid Admin Area binds the plan's.
 */
class WordPressBlacklistTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function application(User $user): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function forbid(): void
    {
        $this->app->instance(WordPressBlacklist::class, new class implements WordPressBlacklist
        {
            public function pluginsNotToActivate(Application $application): array
            {
                return ['hello-dolly'];
            }

            public function pluginsNotToInstall(Application $application): array
            {
                return ['wp-file-manager'];
            }

            public function themesNotToInstall(Application $application): array
            {
                return ['astra'];
            }
        });
    }

    public function test_community_forbids_nothing(): void
    {
        $this->assertInstanceOf(NoWordPressBlacklist::class, app(WordPressBlacklist::class));
    }

    public function test_a_forbidden_install_is_refused_with_the_old_message_before_it_is_queued(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->forbid();

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71 (`POST plugins/new/{slug}/install`)
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/wp-file-manager/install")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('errors.plugin.0', 'Plugin "wp-file-manager" is blacklisted and cannot be installed.');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`)
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/astra/install")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50
            ->assertJsonPath('errors.theme.0', 'Theme "astra" is blacklisted and cannot be installed.');

        // A slug in another case is the same wordpress.org slug.
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/WP-File-Manager/install")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('errors.plugin.0', 'Plugin "WP-File-Manager" is blacklisted and cannot be installed.');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('wordpress_async_status', 0);

        // Only the activation is forbidden for this one: it installs.
        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
        Http::fake(['engine.example.com/api/projects/*/wp/plugins/hello-dolly/installed*' => Http::response(['data' => ['plugin' => 'hello-dolly', 'installed' => false]])]);
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/hello-dolly/install")
            ->assertStatus(202);
        Queue::assertPushed(RunWordPressActionJob::class, fn (RunWordPressActionJob $job) => $job->payload['slug'] === 'hello-dolly');
    }

    public function test_a_forbidden_activation_is_refused_before_the_engine_is_asked(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->forbid();

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76 (`PUT plugins/{name}/activate`)
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/hello-dolly/activate")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('errors.plugin.0', 'Plugin "hello-dolly" is blacklisted and cannot be activated.');

        // WordPress ships Hello Dolly as `hello.php`, which the site lists as `hello`.
        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:76
            ->putJson("/api/projects/{$application->id}/wordpress/plugins/hello/activate")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('errors.plugin.0', 'Plugin "hello" is blacklisted and cannot be activated.');

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/activate'));
    }

    public function test_the_plugin_list_marks_a_plugin_the_plan_does_not_let_activate(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->forbid();

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74 -> Plugins::list
        Http::fake(['engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => [
            ['name' => 'akismet', 'status' => 'active', 'version' => '5.0'],
            ['name' => 'hello-dolly', 'status' => 'inactive', 'version' => '1.7'],
            ['name' => 'hello', 'status' => 'inactive', 'version' => '1.7.2'],
        ]])]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:48
            ->getJson("/api/projects/{$application->id}/wordpress/plugins")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/PluginCard.vue:112,138 (`activation_disabled` greys the toggle)
            ->assertJsonPath('data.0.activation_disabled', false)
            ->assertJsonPath('data.1.name', 'hello-dolly')
            ->assertJsonPath('data.1.activation_disabled', true)
            ->assertJsonPath('data.2.name', 'hello')
            ->assertJsonPath('data.2.activation_disabled', true);
    }

    public function test_the_searches_leave_out_what_the_plan_does_not_let_install(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->forbid();

        // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:136 -> Plugins::search
        Http::fake([
            'engine.example.com/api/projects/wpsite/wp/plugins/search*' => Http::response(['data' => [
                ['name' => 'WP File Manager', 'slug' => 'wp-file-manager'],
                ['name' => 'Akismet', 'slug' => 'akismet'],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpThemeController.php:136 -> Themes::search
            'engine.example.com/api/projects/wpsite/wp/themes/search*' => Http::response(['data' => [
                ['name' => 'Astra', 'slug' => 'astra'],
                ['name' => 'Neve', 'slug' => 'neve'],
            ]]),
        ]);
        $this->fakeEngineWordPressCore('wpsite');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65
            ->getJson("/api/projects/{$application->id}/wordpress/plugins/new/search/file")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:65 (`name`)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'akismet');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:65
            ->getJson("/api/projects/{$application->id}/wordpress/themes/new/search/a")
            ->assertOk()
            // CA reads: src/frontend/client-area/src/entities/project/instance-themes.api.ts:65 (`slug`)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'neve');
    }
}

<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\PluginPresenter;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ThemePresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\RunWordPressActionJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A core update unpacks the new release's default theme. With the project's
 * themes on auto-updates, that theme gets them too, as a theme installed
 * through the panel does, so the theme switch still reads on afterwards.
 * Themes that were there keep their own setting.
 *
 * Engine: core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:83 (the read),
 * core/app/Http/Controllers/User/Wp/WpAutoUpdateController.php:154 (the item write).
 */
final class CoreUpdateThemeAutoUpdatesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_theme_the_core_update_adds_gets_auto_updates_when_themes_have_them(): void
    {
        $application = $this->application();
        $this->fakeEngine(
            ['core' => 'minor', 'plugins' => 'on', 'themes' => 'on', 'theme_items' => ['twentytwentyfive' => 'enabled', 'custom' => 'enabled']],
            ['core' => 'minor', 'plugins' => 'on', 'themes' => 'off', 'theme_items' => ['twentytwentyfive' => 'enabled', 'custom' => 'enabled', 'ipsum' => 'disabled']],
        );

        $this->updateCore($application);

        $this->assertSame([['theme_items' => ['ipsum' => 'on']]], $this->itemWrites());
        $this->assertSame(
            WordPressAsyncStatus::FINISHED,
            WordPressAsyncStatus::query()->where('application_id', $application->id)->where('type', WordPressAsyncStatus::CORE)->value('status'),
        );
    }

    public function test_a_theme_the_core_update_adds_gets_none_when_themes_have_none(): void
    {
        $application = $this->application();
        $this->fakeEngine(
            ['core' => 'minor', 'plugins' => 'on', 'themes' => 'off', 'theme_items' => ['twentytwentyfive' => 'disabled']],
            ['core' => 'minor', 'plugins' => 'on', 'themes' => 'off', 'theme_items' => ['twentytwentyfive' => 'disabled', 'ipsum' => 'disabled']],
        );

        $this->updateCore($application);

        $this->assertSame([], $this->itemWrites());
    }

    private function application(): Application
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'wpsite'),
        ]])]);
        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37 (the CA lists `/instances`, rewritten to `/projects`)
        $this->actingAs($user)->getJson('/api/projects')->assertOk();
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), [
            'features' => [EngineFeatures::PROJECT_SOURCE, EngineFeatures::WP_AUTO_UPDATE_ITEMS],
        ]);

        $application = Application::query()->where('engine_username', 'wpsite')->firstOrFail();
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    /**
     * @param  array<string, mixed>  $before  the `data` of `GET wp/auto-update` before the update
     * @param  array<string, mixed>  $after  and after it
     */
    private function fakeEngine(array $before, array $after): void
    {
        $updated = false;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:219 (POST wp/core/update), :112 (wp/core/updates) and :63 (wp/core)
            'engine.example.com/api/projects/wpsite/wp/core*' => function (Request $r) use (&$updated): PromiseInterface {
                $path = (string) parse_url($r->url(), PHP_URL_PATH);
                if (str_ends_with($path, '/wp/core/update')) {
                    $updated = true;

                    // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:219
                    return Http::response(['data' => []]);
                }

                // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:112 (updates), :63 (status)
                return Http::response(['data' => str_ends_with($path, '/wp/core/updates') ? [] : ['installed' => true, 'version' => '7.2']]);
            },
            // Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:52-59 (GET: `theme_items`, name => enabled|disabled), :96 (PUT: the fields written)
            'engine.example.com/api/projects/wpsite/wp/auto-update*' => static function (Request $r) use (&$updated, $before, $after): PromiseInterface {
                if ($r->method() === 'PUT') {
                    // Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:96
                    return Http::response(['data' => $r->data()]);
                }

                // Engine: core/app/System/Project/PhpHosting/WordPress/AutoUpdate.php:52-59
                return Http::response(['data' => $updated ? $after : $before]);
            },
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
            'engine.example.com/api/projects/wpsite/wp/plugins*' => Http::response(['data' => []]),
        ]);
    }

    private function updateCore(Application $application): void
    {
        (new RunWordPressActionJob(
            $application->id,
            RunWordPressActionJob::CORE_UPDATE,
            'user.instance.update_wordpress_finished',
            'user.instance.update_wordpress_failed',
            ['version' => '7.2'],
            WordPressAsyncStatus::CORE,
            WordPressAsyncStatus::CORE,
            'update',
        ))->handle(app(PluginPresenter::class), app(ThemePresenter::class));
    }

    /**
     * @return list<array<string, mixed>> the bodies of `PUT wp/auto-update`
     */
    private function itemWrites(): array
    {
        $writes = [];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            if ($request->method() === 'PUT' && str_contains($request->url(), '/wp/auto-update')) {
                $writes[] = $request->data();
            }
        }

        return $writes;
    }
}

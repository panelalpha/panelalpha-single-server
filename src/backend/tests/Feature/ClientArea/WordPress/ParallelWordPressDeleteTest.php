<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Of parallel deletes of one plugin or theme one deletes it and is logged. The others would find it still installed,
 * answer success too and log a deletion each.
 */
final class ParallelWordPressDeleteTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string, string}>
     */
    public static function items(): array
    {
        return ['a plugin' => ['plugin', 'classic-widgets'], 'a theme' => ['theme', 'twentytwentyfive']];
    }

    #[DataProvider('items')]
    public function test_a_delete_while_another_of_the_item_runs_is_refused_and_not_logged(string $type, string $name): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $site = $this->syncedApplication($user, 'wpsite');
        $site->update(['type' => Application::TYPE_WORDPRESS]);
        $this->fakeEngineWordPressCore('wpsite');

        $installed = true;
        $parallel = null;
        $first = true;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
            "engine.example.com/api/projects/wpsite/wp/{$type}s/{$name}/installed*" => function () use (&$installed) {
                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:244
                return Http::response(['data' => ['installed' => $installed]]);
            },
            "engine.example.com/api/projects/wpsite/wp/{$type}s*" => function ($request) use (&$installed, &$parallel, &$first, $user, $site, $type, $name) {
                if ($request->method() !== 'DELETE') {
                    // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
                    return Http::response(['data' => $installed ? [['name' => $name, 'status' => 'inactive', 'version' => '1.0']] : []]);
                }
                if ($first) {
                    $first = false;
                    $parallel = $this->deleteItem($user, $site, $type, $name);
                }
                $installed = false;

                // Engine: core/app/Http/Controllers/User/Wp/WpPluginController.php:74
                return Http::response(['data' => ['message' => 'Deleted.']]);
            },
        ]);

        $this->deleteItem($user, $site, $type, $name)->assertOk();

        $this->assertNotNull($parallel);
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50 (the CA shows the refusal's `message`)
        $parallel->assertStatus(409)->assertJsonPath('message', "The {$type} '{$name}' is already being deleted. Wait until that has finished.");
        $this->deleteItem($user, $site, $type, $name)->assertStatus(404);
        $this->assertSame(1, ActivityLog::query()->where('action', "user.instance.{$type}.delete")->count());
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function deleteItem(User $user, Application $site, string $type, string $name): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:93
        // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:91
        return $this->actingAs($user)->deleteJson("/api/projects/{$site->id}/wordpress/{$type}s/{$name}");
    }
}

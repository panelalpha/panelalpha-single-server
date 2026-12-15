<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressAsyncStatus;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A catalogue install of `Hello-Dolly` or `Wp-Super-Cache`: wordpress.org
 * names are lower case, and WP-CLI installs nothing for another case.
 */
class CatalogueSlugCaseTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_plugin_or_theme_name_that_is_not_lower_case_is_refused_and_leaves_no_row(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-plugins.api.ts:71
            ->postJson("/api/projects/{$application->id}/wordpress/plugins/new/Hello-Dolly/install")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/plugins/use-plugin-actions.ts:79
            ->assertJsonPath('errors.slug.0', '"Hello-Dolly" is not a wordpress.org name: those are lower case, such as "hello-dolly".');

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-themes.api.ts:73 (`POST themes/new/{slug}/install`)
            ->postJson("/api/projects/{$application->id}/wordpress/themes/new/Twenty-Twenty/install")
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/themes/use-theme-actions.ts:50
            ->assertJsonPath('errors.slug.0', '"Twenty-Twenty" is not a wordpress.org name: those are lower case, such as "twenty-twenty".');

        Queue::assertNothingPushed();
        $this->assertSame(0, WordPressAsyncStatus::query()->where('application_id', $application->id)->count());
    }
}

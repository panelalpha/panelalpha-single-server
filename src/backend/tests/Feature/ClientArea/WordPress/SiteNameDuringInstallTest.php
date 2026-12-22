<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A project is not a WordPress one until its install ended, and the install writes the title it began with. A site
 * name sent meanwhile would change the panel's name alone, so it is refused as for a WordPress project.
 */
final class SiteNameDuringInstallTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string|null, int}>
     */
    public static function installs(): array
    {
        return [
            'a running install' => [WordPressInstall::IN_PROGRESS, 409],
            'a failed install' => [WordPressInstall::FAILED, 200],
            'no install' => [null, 200],
        ];
    }

    #[DataProvider('installs')]
    public function test_a_site_name_is_refused_only_while_wordpress_is_being_installed(?string $install, int $status): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $project = $this->syncedApplication($user);
        $project->update(['type' => Application::TYPE_CUSTOM, 'name' => 'My Project']);
        if ($install !== null) {
            WordPressInstall::query()->create(['application_id' => $project->id, 'status' => $install, 'params' => ['title' => 'My Project']]);
        }

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $answer = $this->actingAs($user)->putJson("/api/projects/{$project->id}/wordpress/site-name", ['name' => 'renamed'])->assertStatus($status);

        if ($status === 409) {
            // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:255 (the alert shows the field's message)
            $answer->assertJsonValidationErrors(['name' => 'The project is still being installed. Try again once the installation has finished.']);
        }
        $this->assertSame($status === 409 ? 'My Project' : 'renamed', $project->fresh()?->name);
    }
}

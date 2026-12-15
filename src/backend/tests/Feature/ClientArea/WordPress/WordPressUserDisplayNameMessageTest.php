<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A display name of tags only (`<img src=x onerror=alert(1)>`) is refused with
 * a message saying WordPress would strip it to nothing, not "field is required".
 */
class WordPressUserDisplayNameMessageTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_tag_only_display_name_is_refused_with_a_message_that_says_why(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);
        $expected = 'The display name must contain text: WordPress removes HTML tags from it, so nothing would be left.';

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:27
            ->postJson("/api/projects/{$application->id}/wordpress/users", [
                'username' => 'editor2',
                'email' => 'editor2@example.com',
                'display_name' => '<img src=x onerror=alert(1)>',
                'password' => 'Str0ng!Passw0rd#2026',
                'role' => 'editor',
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/WordpressUsersView.vue:262 (the refusal under the field it names)
            ->assertJsonPath('errors.display_name.0', $expected);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/wordpress-users.api.ts:36
            ->putJson("/api/projects/{$application->id}/wordpress/users/1", ['email' => 'admin@example.com', 'display_name' => '<b></b>', 'role' => 'administrator'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-users/WordpressUsersView.vue:262 (the refusal under the field it names)
            ->assertJsonPath('errors.display_name.0', $expected);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/wp/users'));
    }
}

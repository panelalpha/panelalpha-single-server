<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Models\Application;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The site name is the project's heading and the browser tab, so it draws at least one character and does not reorder
 * the text around it. Names written with joiners and marks are names like any other.
 */
final class VisibleSiteNameTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string BLANK = 'The name must contain at least one visible character.';

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused(): array
    {
        return [
            'a bidi override' => ["\u{202E}", self::BLANK],
            'combining marks alone' => ["\u{0301}\u{0301}\u{0301}", self::BLANK],
            'an override inside a name' => ["shop\u{202E}gpj.exe", 'The name cannot contain text-direction control characters.'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_name_that_shows_nothing_or_reorders_text_is_refused_wherever_it_is_given(string $name, string $refusal): void
    {
        Http::preventStrayRequests();
        [$user, $site] = $this->site();

        foreach ([
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
            ['PUT', "/api/projects/{$site->id}/wordpress/site-name", []],
            // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
            ['POST', '/api/projects/install', ['service_id' => 1, 'domain_id' => $site->id]],
            ['POST', '/api/projects/from-backup', ['service_id' => 1, 'instance_id' => $site->id, 'backup_id' => 5]],
        ] as [$method, $url, $body]) {
            // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
            // CA reads: src/frontend/client-area/src/views/projects/project/instance.store.ts:255 (the alert shows the field's message)
            $this->actingAs($user)->json($method, $url, $body + ['name' => $name])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['name' => $refusal]);
        }

        $this->assertSame('Shop', $site->fresh()?->name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function accepted(): array
    {
        return [
            'a Persian name with a joiner' => ["فروشگاه\u{200C}من"],
            'a decomposed accent' => ["Cafe\u{0301}"],
            'an emoji' => ["\u{1F469}\u{200D}\u{1F4BB}"],
            'a digit' => ['0'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_name_a_person_can_read_is_accepted(string $name): void
    {
        [$user, $site] = $this->site();
        // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:134
        Http::fake(['engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['option' => 'blogname', 'value' => $name]])]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:12 (`{name}`)
        $this->actingAs($user)->putJson("/api/projects/{$site->id}/wordpress/site-name", ['name' => $name])->assertOk();

        $this->assertSame($name, $site->fresh()?->name);
    }

    /**
     * @return array{User, Application}
     */
    private function site(): array
    {
        $user = User::factory()->create();
        $site = $this->syncedApplication($user, 'wpsite');
        $site->update(['type' => Application::TYPE_WORDPRESS, 'name' => 'Shop']);

        return [$user, $site];
    }
}

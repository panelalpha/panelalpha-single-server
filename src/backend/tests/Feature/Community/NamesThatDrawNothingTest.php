<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PanelAlpha\ClientArea\Contracts\FirstUserCreator;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\Label;
use PanelAlpha\ClientArea\Models\UserApiToken;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Keys, profiles, labels and the server are told apart by name alone, so a
 * name shows at least one character and hides none, on every route that takes
 * it. A record that already has another name stays usable.
 */
final class NamesThatDrawNothingTest extends TestCase
{
    use EngineFixtures;
    use FakesApiAccessEngine;
    use RefreshDatabase;

    private const array REFUSED = ["\u{0301}\u{0301}", "\u{FE0F}\u{FE0F}", "\u{2800}x\u{2800}y", "A\u{2028}B", "A\u{2029}B"];

    private const array REAL = ["علی\u{200C}رضا", "Jose\u{0301}", "\u{1F469}\u{200D}\u{1F4BB}", "\u{2764}\u{FE0F}", "\u{1F1F5}\u{1F1F1}"];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        $this->configureEngine();
        $this->fakeApiAccessEngine();
        $this->owner = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
        Application::query()->create(['engine_id' => 1, 'engine_username' => 'site1', 'status' => 'active']);
        $this->actingAs($this->owner);
    }

    public function test_a_key_needs_a_name_that_shows(): void
    {
        foreach (self::REFUSED as $name) {
            $this->assertRefused($this->createKey(['kind' => 'rest', 'name' => $name]), 'name');
            $this->assertRefused($this->createKey(['kind' => 'mcp', 'name' => $name]), 'name');
            // CA: src/frontend/client-area/src/entities/mcp/mcp.api.ts:77 (the Connect AI route)
            // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:82 (the error under the name field)
            $this->postJson('/api/mcp-tokens', ['name' => $name])->assertStatus(422)->assertJsonValidationErrors('name');
        }
        $this->assertSame(0, UserApiToken::query()->count());

        foreach (self::REAL as $name) {
            $this->assertStoredAs($name, $this->createKey(['kind' => 'rest', 'name' => $name]), 'data.name');
        }
    }

    /**
     * A browser draws any run of spaces as one, and an accent the same however it is encoded.
     */
    public function test_a_key_name_that_looks_like_another_is_taken(): void
    {
        $this->createKey(['kind' => 'rest', 'name' => 'Café key'])->assertCreated();

        foreach (["Café\u{00A0}key", "Café\u{2003}key", 'Café  key', "Cafe\u{0301} key"] as $name) {
            $this->assertRefused($this->createKey(['kind' => 'rest', 'name' => $name]), 'name');
        }
        $this->createKey(['kind' => 'rest', 'name' => 'Cafékey'])->assertCreated();
        $this->assertSame(2, UserApiToken::query()->count());
    }

    public function test_a_profile_takes_names_that_show_and_keeps_the_stored_ones(): void
    {
        foreach (['first_name', 'last_name', 'company_name'] as $field) {
            foreach (self::REFUSED as $name) {
                $this->assertRefused($this->saveProfile([$field => $name]), $field);
            }
            foreach (self::REAL as $name) {
                $this->saveProfile([$field => $name])->assertOk();
                $this->assertSame($name, $this->owner->refresh()->getAttribute($field));
            }
        }

        $this->owner->forceFill(['first_name' => "\u{0301}\u{0301}"])->save();
        $this->saveProfile(['first_name' => "\u{0301}\u{0301}", 'company_name' => 'Engines'])->assertOk();
        $this->assertSame('Engines', $this->owner->refresh()->company_name);
        // An empty last or company name is no name, not a blank one.
        $this->saveProfile(['last_name' => '', 'company_name' => null])->assertOk();
    }

    public function test_the_server_needs_a_name_that_shows_and_keeps_the_stored_one(): void
    {
        $settings = app(PanelSettings::class);
        foreach (self::REFUSED as $name) {
            $this->assertRefused($this->saveSettings(['name' => $name]), 'name');
        }
        $this->assertNull($settings->get('userapp.name'));

        $settings->set('userapp.name', "\u{0301}\u{0301}");
        $this->saveSettings(['name' => "\u{0301}\u{0301}", 'default_date_format' => 'YYYY-MM-DD'])->assertOk();
        $this->assertSame('YYYY-MM-DD', $settings->get('userapp.default-date-format'));
        $this->saveSettings(['name' => "سرور\u{200C}من"])->assertOk();
        $this->assertSame("سرور\u{200C}من", $settings->get('userapp.name'));
    }

    public function test_the_setup_needs_names_that_show(): void
    {
        $this->app['auth']->forgetGuards();
        User::query()->delete();

        foreach (['server_name', 'name'] as $field) {
            foreach (self::REFUSED as $name) {
                // The route's throttle is not what is tested here.
                Cache::flush();
                // CA: src/frontend/client-area/src/views/wizard/wizard.api.ts:27
                // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the validation errors)
                $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')->postJson('/api/community/setup', [
                    'server_name' => 'My panel', 'name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'Str0ng!Passw0rd', 'password_confirmation' => 'Str0ng!Passw0rd', $field => $name,
                ])->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }
        $this->assertSame(0, User::query()->count());
    }

    /**
     * The Hub gives the first user's name; nobody is there to correct it.
     */
    public function test_a_first_user_whose_given_name_does_not_show_is_named_after_the_address(): void
    {
        $user = app(FirstUserCreator::class)->createWithGeneratedPassword('grace@example.com', "\u{0301}\u{0301}");
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame(['grace', null], [$user->name, $user->first_name]);

        $user = app(FirstUserCreator::class)->createWithGeneratedPassword('hopper@example.com', "Grace\u{202E} Hopper");
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame(['Grace Hopper', 'Grace', 'Hopper'], [$user->name, $user->first_name, $user->last_name]);
    }

    public function test_a_label_needs_a_title_that_shows_on_both_routes(): void
    {
        $project = Application::query()->firstOrFail();
        foreach (self::REFUSED as $title) {
            // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
            $this->postJson('/api/labels', ['title' => $title, 'color' => '#00ff00'])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:265 (the error stays inline in the Add panel)
                ->assertJsonValidationErrors('title');
        }
        $this->assertSame(0, Label::query()->count());

        // A label stored before goes on no project, and can still be taken off one and deleted.
        $blank = "\u{0301}\u{0301}";
        $label = Label::query()->create(['user_id' => $this->owner->id, 'title' => $blank, 'color' => '#00ff00']);
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:32
        $this->postJson("/api/projects/{$project->id}/labels", ['title' => $blank])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:265 (the error stays inline in the Add panel)
            ->assertJsonPath('errors.title.0', 'The title must contain at least one visible character.');
        $project->applicationLabels()->create(['label_id' => $label->id, 'title' => $blank, 'color' => '#00ff00']);
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:41
        $this->deleteJson("/api/projects/{$project->id}/labels", ['title' => $blank])->assertOk();
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:47
        $this->deleteJson('/api/labels', ['title' => $blank])->assertOk();
        $this->assertSame(0, Label::query()->count());
    }

    /**
     * @param  array<string, string>  $key
     */
    private function createKey(array $key): TestResponse
    {
        // CA: src/frontend/client-area/src/entities/user-api/user-api.api.ts:147
        // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:82 (the error under the name field)
        return $this->postJson('/api/user-api/tokens', $key);
    }

    /**
     * @param  array<string, string|null>  $fields
     */
    private function saveProfile(array $fields): TestResponse
    {
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:566 (the refusal's `message`)
        return $this->putJson('/api/user/edit', $fields + ['first_name' => $this->owner->first_name, 'last_name' => 'Lovelace']);
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function saveSettings(array $fields): TestResponse
    {
        // CA: src/frontend/client-area/src/views/account/settings/free-settings.api.ts:28
        // CA reads: src/frontend/client-area/src/views/account/settings/SettingsView.vue:826 (`fail` maps the 422 `errors` to the fields by request key)
        return $this->putJson('/api/community/settings', $fields + ['name' => 'Office box', 'default_language' => 'en', 'default_date_format' => 'DD.MM.YYYY']);
    }

    private function assertRefused(TestResponse $response, string $field): void
    {
        // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:82 (the error under the name field)
        $response->assertStatus(422)->assertJsonValidationErrors($field);
    }

    private function assertStoredAs(string $name, TestResponse $response, string $path): void
    {
        // CA reads: src/frontend/client-area/src/entities/user-api/user-api.api.ts:142 (the API tab lists the keys)
        $response->assertCreated()->assertJsonPath($path, $name);
    }
}

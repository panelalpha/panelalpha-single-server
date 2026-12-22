<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Http\Requests\WordPress\WordPressConfigSetRequest;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Projects\ProjectSecrets;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The project's credentials leave the panel only through the logged reveal:
 * the config list and the installation details carry a mask, and a separate
 * request behind the password confirmation answers one value.
 * @see packages/client-area/src/components/cards/details/InstallationDetailsCard.vue:42
 * @see packages/client-area/src/components/dataIterator/tables/ConfigsTable.vue:110
 */
class ProjectSecretsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const WP_CONFIG = [
        ['name' => 'DB_NAME', 'value' => 'wpsite_db', 'type' => 'constant'],
        ['name' => 'DB_USER', 'value' => 'db-user-4', 'type' => 'constant'],
        ['name' => 'DB_PASSWORD', 'value' => 'db-secret-1', 'type' => 'constant'],
        ['name' => 'AUTH_KEY', 'value' => 'auth-secret-2', 'type' => 'constant'],
        ['name' => 'NONCE_SALT', 'value' => 'nonce-secret-3', 'type' => 'constant'],
        ['name' => 'WP_DEBUG', 'value' => 'false', 'type' => 'constant'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // A stateful origin, so Sanctum starts the session the confirmation reads.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'wpsite');
        $application->update(['type' => Application::TYPE_WORDPRESS]);

        return $application;
    }

    private function fakeConfig(): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => self::WP_CONFIG]),
        ]);
    }

    private function confirmPassword(User $user): void
    {
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'password'])
            ->assertOk();
    }

    public function test_the_config_list_carries_masks_instead_of_the_keys_and_salts(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeConfig();

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:20 (`fetchActiveInstanceConfig`)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/ConfigsTable.vue:104 (`item.value`, `item.type`)
        $response = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/config")
            ->assertOk();

        $rows = array_column((array) $response->json('data'), null, 'name');

        $this->assertSame(ProjectSecrets::MASK, $rows['DB_USER']['value']);
        $this->assertTrue($rows['DB_USER']['secret']);
        $this->assertSame(ProjectSecrets::MASK, $rows['DB_PASSWORD']['value']);
        $this->assertTrue($rows['DB_PASSWORD']['secret']);
        $this->assertSame(ProjectSecrets::MASK, $rows['AUTH_KEY']['value']);
        $this->assertTrue($rows['AUTH_KEY']['secret']);
        $this->assertSame(ProjectSecrets::MASK, $rows['NONCE_SALT']['value']);
        $this->assertTrue($rows['NONCE_SALT']['secret']);

        // Everything else keeps its value and is not flagged.
        $this->assertSame('wpsite_db', $rows['DB_NAME']['value']);
        $this->assertArrayNotHasKey('secret', $rows['DB_NAME']);
        $this->assertSame('false', $rows['WP_DEBUG']['value']);

        $body = (string) $response->getContent();
        foreach (['db-user-4', 'db-secret-1', 'auth-secret-2', 'nonce-secret-3'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_the_installation_details_mask_the_database_user_and_password(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeConfig();

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DomainController.php:46
            'engine.example.com/api/projects/wpsite/domains' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCoreController.php:63
            'engine.example.com/api/projects/wpsite/wp/core*' => Http::response(['data' => ['version' => '6.5']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpOptionController.php:104
            'engine.example.com/api/projects/wpsite/wp/options/blogname*' => Http::response(['data' => ['value' => 'My Shop']]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => self::WP_CONFIG]),
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/instance.api.ts:17
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/details/installation-details.ts:6 (`database_password`)
        $response = $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/installation-details")
            ->assertOk()
            ->assertJsonPath('data.database_name', 'wpsite_db')
            ->assertJsonPath('data.database_user', ProjectSecrets::MASK)
            ->assertJsonPath('data.database_password', ProjectSecrets::MASK);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('db-user-4', $body);
        $this->assertStringNotContainsString('db-secret-1', $body);
    }

    public function test_reveal_answers_the_value_only_after_a_password_confirmation(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeConfig();

        // The CA posts the name of the secret the user asked to see.
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/SecretValue.vue:82
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_PASSWORD'])
            ->assertStatus(423)
            ->assertJsonPath('message', 'Password confirmation required.');

        // Nothing was revealed, and the refusal is in the project's log.
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'user.instance.secret.reveal',
            'application_id' => $application->id,
            'user_id' => $user->id,
        ]);
        $refused = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertFalse($refused->payload['granted']);
        $this->assertSame('DB_PASSWORD', $refused->payload['secret']);
        $this->assertSame(423, $refused->payload['status']);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21
        $this->actingAs($user)
            ->postJson('/api/user/confirm-password', ['password' => 'password'])
            ->assertOk();

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_PASSWORD'])
            ->assertOk()
            ->assertJsonPath('data.secret', 'DB_PASSWORD')
            ->assertJsonPath('data.value', 'db-secret-1');

        // The database login answers through the same reveal.
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:69
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_USER'])
            ->assertOk()
            ->assertJsonPath('data.value', 'db-user-4');

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:69
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'AUTH_KEY'])
            ->assertOk()
            ->assertJsonPath('data.value', 'auth-secret-2');

        // Every request is logged, granted ones too, with the caller's address.
        $this->assertSame(4, ActivityLog::query()->where('action', 'user.instance.secret.reveal')->count());
        $granted = ActivityLog::query()->where('action', 'user.instance.secret.reveal')->latest('id')->firstOrFail();
        $this->assertTrue($granted->payload['granted']);
        $this->assertSame('AUTH_KEY', $granted->payload['secret']);
        $this->assertSame(TestNetwork::LOOPBACK, $granted->ip_address);
        $this->assertSame('POST', $granted->request_method);
        $this->assertArrayHasKey('user_agent', $granted->payload);
        // The value itself is never written.
        $this->assertStringNotContainsString('auth-secret-2', (string) $granted->getRawOriginal('payload'));
    }

    public function test_reveal_asks_again_once_the_panel_reports_the_confirmation_expired(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeConfig();
        $expiredAt = time() - (int) config('auth.password_confirm_2fa_seconds') - 60;

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => $expiredAt])
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_PASSWORD'])
            ->assertStatus(423)
            ->assertJsonMissingPath('data.value');
    }

    public function test_reveal_reads_a_secret_the_engine_lists_masked(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $sent = [];
        Http::fake([
            // Engine: core/app/System/Project/PhpHosting/WordPress/Config.php:52-87 (listMasked: DB_PASSWORD, *_KEY, *_SALT read as value null, masked true)
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'DB_USER', 'value' => 'db-user-4', 'type' => 'constant'],
                ['name' => 'DB_PASSWORD', 'value' => null, 'type' => 'constant', 'masked' => true],
                ['name' => 'NONCE_SALT', 'value' => null, 'type' => 'constant', 'masked' => true],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), the bare {exit_code, stdout, stderr}
            'engine.example.com/api/projects/wpsite/wp/command*' => static function ($request) use (&$sent) {
                $sent[] = $request->data()['args'] ?? null;

                // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> WP-CLI `config get` prints the value and a newline
                return Http::response(['exit_code' => 0, 'stdout' => "db-secret-1\n", 'stderr' => '']);
            },
        ]);
        $this->confirmPassword($user);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:69
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_PASSWORD'])
            ->assertOk()
            ->assertJsonPath('data.value', 'db-secret-1');
        $this->assertSame([['config', 'get', 'DB_PASSWORD', '--type=constant']], $sent);

        // A value the list carries is answered from the list, with no WP-CLI run.
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:69
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_USER'])
            ->assertOk()
            ->assertJsonPath('data.value', 'db-user-4');
        $this->assertCount(1, $sent);
    }

    public function test_reveal_answers_null_for_a_masked_secret_wp_config_does_not_define(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/System/Project/PhpHosting/WordPress/Config.php:52-87 (a masked row)
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'NONCE_SALT', 'value' => null, 'type' => 'constant', 'masked' => true],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(); WP-CLI exits 1 for an undefined constant
            'engine.example.com/api/projects/wpsite/wp/command*' => Http::response(['exit_code' => 1, 'stdout' => '', 'stderr' => "Error: The constant 'NONCE_SALT' is not defined in the 'wp-config.php' file."]),
        ]);
        $this->confirmPassword($user);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:69
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'NONCE_SALT'])
            ->assertOk()
            ->assertJsonPath('data.value', null);
    }

    public function test_a_constant_the_engine_masks_is_listed_masked_and_can_be_revealed(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $sent = [];
        Http::fake([
            // Engine: core/app/System/Project/PhpHosting/WordPress/Config.php:73-76 (isSecret: DB_PASSWORD, any *_KEY or *_SALT, a constant the user added included)
            'engine.example.com/api/projects/wpsite/wp/config*' => Http::response(['data' => [
                ['name' => 'WP_DEBUG', 'value' => 'false', 'type' => 'constant'],
                ['name' => 'FOO_KEY', 'value' => null, 'type' => 'constant', 'masked' => true],
            ]]),
            // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> run(), WP-CLI `config get` prints the value and a newline
            'engine.example.com/api/projects/wpsite/wp/command*' => static function ($request) use (&$sent) {
                $sent[] = $request->data()['args'] ?? null;

                // Engine: core/app/Http/Controllers/User/Wp/WpCliController.php:61 -> the bare {exit_code, stdout, stderr}
                return Http::response(['exit_code' => 0, 'stdout' => "secretvalue123\n", 'stderr' => '']);
            },
        ]);

        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:20 (`fetchActiveInstanceConfig`)
        // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/ConfigsTable.vue:48 (`item.value`, `item.secret`)
        $rows = array_column((array) $this->actingAs($user)
            ->getJson("/api/projects/{$application->id}/wordpress/config")
            ->assertOk()
            ->json('data'), null, 'name');
        $this->assertSame(ProjectSecrets::MASK, $rows['FOO_KEY']['value']);
        $this->assertTrue($rows['FOO_KEY']['secret']);
        $this->assertArrayNotHasKey('secret', $rows['WP_DEBUG']);

        $this->confirmPassword($user);
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/PasswordConfirmModal.vue:69
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'FOO_KEY'])
            ->assertOk()
            ->assertJsonPath('data.value', 'secretvalue123');
        $this->assertSame([['config', 'get', 'FOO_KEY', '--type=constant']], $sent);
    }

    public function test_the_mask_sent_back_as_a_secrets_value_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:67
            'engine.example.com/api/projects/wpsite/wp/config?*' => Http::response(['data' => self::WP_CONFIG]),
            // Engine: core/app/Http/Controllers/User/Wp/WpConfigController.php:318 (a PUT of one constant)
            'engine.example.com/api/projects/wpsite/wp/config/*' => Http::response(['data' => ['message' => 'ok']]),
        ]);

        // A REST client that reads the list and writes a row back unchanged sends the mask.
        foreach (['DB_PASSWORD', 'DB_USER', 'AUTH_KEY', 'FOO_KEY'] as $name) {
            // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41 (`Api.put(.../wordpress/config/{name}`, {value, type})`)
            $this->actingAs($user)
                ->putJson("/api/projects/{$application->id}/wordpress/config/{$name}", ['value' => ProjectSecrets::MASK, 'type' => 'constant'])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/WordpressConfigView.vue:192 (the error under the value field)
                ->assertJsonValidationErrors(['value' => WordPressConfigSetRequest::MASK_REFUSAL]);
        }
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT');

        // A real value is written; so is the same text for a constant that is no secret.
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/config/DB_PASSWORD", ['value' => 'n3w-Secret', 'type' => 'constant'])
            ->assertOk();
        // CA: src/frontend/client-area/src/views/projects/project/advanced/wordpress-config/wordpress-config.api.ts:41
        $this->actingAs($user)
            ->putJson("/api/projects/{$application->id}/wordpress/config/MY_LABEL", ['value' => ProjectSecrets::MASK, 'type' => 'constant'])
            ->assertOk();
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/config/DB_PASSWORD') && $r['value'] === 'n3w-Secret');
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/config/MY_LABEL') && $r['value'] === ProjectSecrets::MASK);
    }

    public function test_reveal_refuses_a_name_that_is_not_a_secret(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeConfig();
        $this->confirmPassword($user);

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        // CA reads: src/frontend/client-area/src/entities/project/ui/secrets/SecretValue.vue:82
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_NAME'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('secret');

        $this->assertDatabaseHas('activity_logs', [
            'action' => 'user.instance.secret.reveal',
            'application_id' => $application->id,
        ]);
    }

    public function test_reveal_is_throttled_per_user(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        $this->fakeConfig();
        $this->confirmPassword($user);

        for ($i = 0; $i < 10; $i++) {
            // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
            $this->actingAs($user)
                ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_PASSWORD'])
                ->assertOk();
        }

        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        $this->actingAs($user)
            ->postJson("/api/projects/{$application->id}/secrets/reveal", ['secret' => 'DB_PASSWORD'])
            ->assertStatus(429);

        // The refusal the throttle answers leaves a row too, in the project's
        // log like every other attempt: the throttle runs ahead of the route's
        // own middleware and throws, so the limiter records it itself.
        $this->assertSame(11, ActivityLog::query()->where('action', 'user.instance.secret.reveal')->count());
        $throttled = ActivityLog::query()->latest('id')->firstOrFail();
        $this->assertFalse($throttled->payload['granted']);
        $this->assertSame(429, $throttled->payload['status']);
        $this->assertSame('DB_PASSWORD', $throttled->payload['secret']);
        $this->assertSame($application->id, $throttled->application_id);
        $this->assertSame($user->id, $throttled->user_id);
    }

    public function test_reveal_requires_authentication(): void
    {
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:15
        $this->postJson('/api/projects/1/secrets/reveal', ['secret' => 'DB_PASSWORD'])->assertUnauthorized();
    }
}

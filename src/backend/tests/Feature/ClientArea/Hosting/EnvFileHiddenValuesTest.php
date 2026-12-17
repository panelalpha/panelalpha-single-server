<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\EnvFileConfirmation;
use PanelAlpha\ClientArea\Hosting\EnvFileMask;
use PanelAlpha\ClientArea\Models\ActivityLog;
use PanelAlpha\ClientArea\Models\Application;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * Contract (the env file gate, `confirm` of the 423 answer):
 * - CA: packages/client-area/src/views/instance/advanced/EnvFile.vue:355 (reveal, read) and :420 (save); the confirm
 *   call sends `{password}` or `{code}` and reads `confirm` of the 423 and the field errors of the 422.
 * - No Engine call: the gate answers before the Engine is asked.
 * - Rule: 2FA on = `code`; else a generated password = no confirmation; else `password`. A skipped account
 *   passes the gate and `/confirm` stores no session mark. `/confirm` is throttled to 5 a minute per user (429).
 *
 * The env file editor in the browser shows names, not values: the read masks
 * every value, one value is read through `reveal` after the account's password
 * (or its authenticator code with two-factor authentication on), a save needs
 * the same confirmation and keeps the values it was sent masked, and the
 * activity log records the names that were read or changed, never a value.
 *
 * Every value here is fake.
 */
class EnvFileHiddenValuesTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const array VARS = [
        ['key' => 'APP_ENV', 'value' => 'production', 'masked' => false],
        ['key' => 'API_TOKEN', 'value' => 'fake-token-0001', 'masked' => false],
        ['key' => 'DB_PASSWORD', 'value' => 'fake pass 0002', 'masked' => false],
        ['key' => 'EMPTY_ONE', 'value' => '', 'masked' => false],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // A stateful origin: the Client Area's own requests carry the session.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    private function containerApplication(User $user): Application
    {
        return $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
    }

    /**
     * @param  array<int, mixed>  $saved  every `env_vars` map the Engine was sent
     */
    private function fakeEngineVars(array &$saved = []): void
    {
        Http::fake([
            'engine.example.com/api/projects/site1/env-vars*' => function (Request $request) use (&$saved) {
                if ($request->method() === 'PUT') {
                    $saved[] = $request['env_vars'];

                    // Engine: core/app/Http/Controllers/User/EnvVarsController.php:122 -> EnvVarsController::update, {data:{keys}}
                    return Http::response(['data' => ['keys' => array_keys((array) $request['env_vars'])]]);
                }

                // Engine: core/app/Http/Controllers/User/EnvVarsController.php:49 -> EnvVarsController::index, EnvVarsResource {data:{vars,applied_keys}}
                return Http::response(['data' => ['vars' => self::VARS, 'applied_keys' => []]]);
            },
        ]);
    }

    private function url(Application $application, string $suffix = ''): string
    {
        return "/api/server-accounts/{$application->id}/projects/{$application->id}/env-file{$suffix}";
    }

    public function test_the_browser_gets_every_value_masked(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:51
            ->getJson($this->url($application, '?path='.urlencode('project/.env')))
            ->assertOk();

        $this->assertSame(
            'APP_ENV='.EnvFileMask::MASK."\nAPI_TOKEN=".EnvFileMask::MASK."\nDB_PASSWORD=".EnvFileMask::MASK."\nEMPTY_ONE=\n",
            $response->json('contents'),
        );
        $this->assertSame([EnvFileMask::MASK, EnvFileMask::MASK, EnvFileMask::MASK, ''], array_column((array) $response->json('parsed'), 'value'));
        $this->assertTrue($response->json('masked'));
        foreach (['production', 'fake-token-0001', 'fake pass 0002'] as $value) {
            $this->assertStringNotContainsString($value, (string) $response->getContent());
        }
    }

    public function test_an_api_key_without_a_session_reads_the_values(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $response = $this->withoutHeader('Origin')->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:51
            ->getJson($this->url($application, '?path='.urlencode('project/.env')))
            ->assertOk();

        $this->assertStringContainsString('API_TOKEN=fake-token-0001', (string) $response->json('contents'));
        $this->assertFalse($response->json('masked'));
    }

    /** The env_var_set tool's own route stores values as the env file does, so it needs the same confirmation. */
    public function test_the_env_vars_route_asks_the_browser_for_the_password_before_it_stores_a_value(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);
        $body = ['env_vars' => ['API_TOKEN' => 'fake-token-0009'], 'apply' => 'none'];

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59 (new: the env_var_set tool's own route, the save's other door; no page calls it)
            ->putJson("/api/projects/{$application->id}/env-vars", $body)
            ->assertStatus(423)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:101
            ->assertJsonPath('confirm', 'password');
        $this->assertSame([], $saved);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), ['password' => 'password'])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59 (new: the env_var_set tool's own route, the save's other door; no page calls it)
            ->putJson("/api/projects/{$application->id}/env-vars", $body)
            ->assertOk();
        $this->assertSame([['API_TOKEN' => 'fake-token-0009']], $saved);
    }

    /** A user who may not change env values is refused, not asked for a password the confirmation would then refuse. */
    public function test_the_env_vars_route_refuses_a_user_without_the_privilege_before_it_asks_for_the_password(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);
        $this->denyPrivilege('hosting.manage_env_file');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59 (new: the env_var_set tool's own route, the save's other door; no page calls it)
            ->putJson("/api/projects/{$application->id}/env-vars", ['env_vars' => ['API_TOKEN' => 'fake-token-0011'], 'apply' => 'none'])
            ->assertForbidden();
        $this->assertSame([], $saved);
    }

    public function test_an_api_key_without_a_session_stores_env_vars_with_the_route(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);

        $this->withoutHeader('Origin')->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59 (new: a REST client given `<panel>/api` calls the env_var_set tool's route with its key)
            ->putJson("/api/projects/{$application->id}/env-vars", ['env_vars' => ['API_TOKEN' => 'fake-token-0010'], 'apply' => 'none'])
            ->assertOk();
        $this->assertSame([['API_TOKEN' => 'fake-token-0010']], $saved);
    }

    public function test_a_reveal_asks_for_the_password_first_then_answers_one_value_and_logs_its_name(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();
        $body = ['path' => 'project/.env', 'key' => 'DB_PASSWORD'];

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), $body)
            ->assertStatus(423)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:101
            ->assertJsonPath('confirm', 'password');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), ['password' => 'not-the-password'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvConfirmModal.vue:126-127
            ->assertJsonValidationErrors('password');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), ['password' => 'password'])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), $body)
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvFileView.vue:639
            ->assertExactJson(['key' => 'DB_PASSWORD', 'value' => 'fake pass 0002']);

        // The granted confirmation, then the reveal with the name it read; the password and the value go nowhere.
        $entries = ActivityLog::query()->orderBy('id')->get();
        $this->assertSame(['user.hosting.env_file.confirm', 'user.hosting.env_file.reveal.project'], $entries->pluck('action')->all());
        $this->assertNull($entries->first()?->payload);
        $reveal = $entries->last();
        $this->assertSame(['path' => 'project/.env', 'key' => 'DB_PASSWORD'], $reveal?->payload);
        $this->assertSame($user->id, $reveal?->user_id);
        $this->assertSame($application->id, $reveal?->application_id);
    }

    public function test_with_two_factor_on_the_authenticator_code_confirms(): void
    {
        $user = User::factory()->create();
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), ['path' => 'project/.env', 'key' => 'API_TOKEN'])
            ->assertStatus(423)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:101
            ->assertJsonPath('confirm', 'code');

        // The password alone is not the second factor.
        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), ['password' => 'password'])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvConfirmModal.vue:126-127
            ->assertJsonValidationErrors('code');

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
            ->assertOk();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), ['path' => 'project/.env', 'key' => 'API_TOKEN'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvFileView.vue:639
            ->assertJsonPath('value', 'fake-token-0001');
    }

    public function test_a_confirmation_expires(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $this->actingAs($user)->withSession([EnvFileConfirmation::SESSION_KEY => now()->unix() - EnvFileConfirmation::WINDOW])
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), ['path' => 'project/.env', 'key' => 'API_TOKEN'])
            ->assertStatus(423);
    }

    public function test_a_save_needs_the_confirmation_and_writes_nothing_without_it(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
            ->putJson($this->url($application), ['path' => 'project/.env', 'mode' => 'raw', 'contents' => "APP_ENV=staging\n", 'restart' => false])
            ->assertStatus(423);

        $this->assertSame([], $saved);
        $this->assertSame(0, ActivityLog::query()->count());
    }

    public function test_a_save_keeps_the_masked_values_and_logs_the_changed_names_only(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);
        $m = EnvFileMask::MASK;

        $this->actingAs($user)->withSession([EnvFileConfirmation::SESSION_KEY => now()->unix()])
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
            ->putJson($this->url($application), [
                'path' => 'project/.env',
                'mode' => 'raw',
                'contents' => "APP_ENV={$m}\nAPI_TOKEN=fake-token-0003\nNEW_ONE=fake-new-0004\n",
                'restart' => false,
            ])
            ->assertOk();

        $this->assertSame([[
            'APP_ENV' => 'production',
            'API_TOKEN' => 'fake-token-0003',
            'NEW_ONE' => 'fake-new-0004',
        ]], $saved);

        $entry = ActivityLog::query()->sole();
        $this->assertSame('user.hosting.env_file.update.project', $entry->action);
        $this->assertSame(
            ['path' => 'project/.env', 'added' => ['NEW_ONE'], 'changed' => ['API_TOKEN'], 'removed' => ['DB_PASSWORD', 'EMPTY_ONE']],
            $entry->payload,
        );
    }

    public function test_a_masked_value_the_stored_file_cannot_resolve_is_refused(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);

        $this->actingAs($user)->withSession([EnvFileConfirmation::SESSION_KEY => now()->unix()])
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
            ->putJson($this->url($application), [
                'path' => 'project/.env',
                'mode' => 'raw',
                'contents' => 'RENAMED_TOKEN='.EnvFileMask::MASK."\n",
                'restart' => false,
            ])
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvFileView.vue:591
            ->assertJsonValidationErrors('contents');

        $this->assertSame([], $saved);
    }

    public function test_a_classic_file_keeps_its_lines_when_saved_with_masks(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $stored = "# app\nexport API_TOKEN=\"fake token 5\" # rotate\nCERT='fake-1\nfake-2'\nDEBUG=false\n";
        $written = null;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists (a response per read: the page, then the save)
            'engine.example.com/api/projects/site1/files/exists*' => fn () => Http::response(['exists' => true, 'path' => 'project/.env']),
            // Engine: core/app/Http/Controllers/User/FileController.php:625 -> files/download
            'engine.example.com/api/projects/site1/files/download*' => fn () => Http::response($stored),
            'engine.example.com/api/projects/site1/files/upload' => function (Request $request) use (&$written) {
                $written = preg_match('/name="file"; filename="[^"]*"\r\n(?:[^\r\n]+\r\n)*\r\n([\s\S]*?)\r\n--/', $request->body(), $m) === 1 ? $m[1] : null;

                // Engine: core/app/Http/Controllers/User/FileController.php:665 -> files/upload {success:true}
                return Http::response(['success' => true]);
            },
        ]);

        $masked = (string) $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:51
            ->getJson($this->url($application, '?path='.urlencode('project/.env')))
            ->assertOk()
            ->json('contents');
        $this->assertStringNotContainsString('fake', $masked);

        $this->actingAs($user)->withSession([EnvFileConfirmation::SESSION_KEY => now()->unix()])
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
            ->putJson($this->url($application), [
                'path' => 'project/.env',
                'mode' => 'raw',
                'contents' => str_replace('DEBUG='.EnvFileMask::MASK, 'DEBUG=true', $masked),
                'restart' => false,
            ])
            ->assertOk();

        $this->assertSame(str_replace('DEBUG=false', 'DEBUG=true', $stored), $written);
    }

    private function generatedUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['password_generated' => true])->save();

        return $user;
    }

    private function enableTwoFactor(User $user): void
    {
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->forceFill(['two_factor_secret' => encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
    }

    public function test_two_factor_on_wins_over_a_generated_password(): void
    {
        $user = $this->generatedUser();
        $this->enableTwoFactor($user);
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), ['path' => 'project/.env', 'key' => 'API_TOKEN'])
            ->assertStatus(423)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:101
            ->assertJsonPath('confirm', 'code');
    }

    public function test_a_generated_password_with_two_factor_off_reveals_and_logs_the_name(): void
    {
        $user = $this->generatedUser();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), ['path' => 'project/.env', 'key' => 'DB_PASSWORD'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvFileView.vue:639
            ->assertExactJson(['key' => 'DB_PASSWORD', 'value' => 'fake pass 0002']);

        $entry = ActivityLog::query()->sole();
        $this->assertSame('user.hosting.env_file.reveal.project', $entry->action);
        $this->assertSame(['path' => 'project/.env', 'key' => 'DB_PASSWORD'], $entry->payload);
    }

    public function test_a_generated_password_with_two_factor_off_saves_without_a_confirmation(): void
    {
        $user = $this->generatedUser();
        $application = $this->containerApplication($user);
        $saved = [];
        $this->fakeEngineVars($saved);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:59
            ->putJson($this->url($application), ['path' => 'project/.env', 'mode' => 'raw', 'contents' => "APP_ENV=staging\n", 'restart' => false])
            ->assertOk();

        $this->assertSame([['APP_ENV' => 'staging']], $saved);
    }

    public function test_the_confirm_call_of_a_generated_password_answers_and_stores_no_mark(): void
    {
        $user = $this->generatedUser();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), [])
            ->assertOk();

        $this->assertFalse(session()->has(EnvFileConfirmation::SESSION_KEY));
    }

    public function test_after_a_password_is_set_the_gate_asks_for_it_again(): void
    {
        $user = $this->generatedUser();
        $application = $this->containerApplication($user);
        $this->fakeEngineVars();
        $body = ['path' => 'project/.env', 'key' => 'API_TOKEN'];

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), $body)
            ->assertOk();

        // The user sets a password (no current one is asked for a generated password) to confirm with.
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($user)
            ->putJson('/api/user/password', [
                'password' => 'New-Password1!',
                'password_confirmation' => 'New-Password1!',
            ])
            ->assertOk();
        $this->assertFalse((bool) $user->fresh()?->password_generated);

        $this->actingAs($user->fresh())
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:86 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/reveal'), $body)
            ->assertStatus(423)
// CA reads: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:101
            ->assertJsonPath('confirm', 'password');
    }

    public function test_the_confirm_call_is_limited_to_five_a_minute(): void
    {
        $user = User::factory()->create();
        $application = $this->containerApplication($user);

        // Five tries are answered (wrong password: 422), the sixth is throttled.
        foreach (range(1, 5) as $try) {
            $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
                ->postJson($this->url($application, '/confirm'), ['password' => 'not-the-password'])
                ->assertStatus(422);
        }

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/projects/project/advanced/env-file/env-file.api.ts:92 (new endpoint: the legacy editor showed every value)
            ->postJson($this->url($application, '/confirm'), ['password' => 'not-the-password'])
            ->assertStatus(429);
    }
}

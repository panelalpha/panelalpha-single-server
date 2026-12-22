<?php

namespace Tests\Feature\Community;

use App\Http\Middleware\AddPanelUrlToStatefulDomains;
use App\Models\User;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The first-run wizard's data step (`POST /api/community/setup`).
 */
class SetupTest extends TestCase
{
    use EngineFixtures;
    use RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function body(array $override = []): array
    {
        return array_merge([
            'server_name' => 'My panel',
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'Valid-Password1!',
            'password_confirmation' => 'Valid-Password1!',
        ], $override);
    }

    private function submit(array $override = [], bool $stateful = true): \Illuminate\Testing\TestResponse
    {
        $client = $stateful ? $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080') : $this;

        return $client->postJson('/api/community/setup', $this->body($override));
    }

    public function test_it_creates_the_user_names_the_server_and_logs_in(): void
    {
        // CA reads: src/frontend/client-area/src/views/wizard/wizard.api.ts:27 (the status only; the Hub step follows at :146)
        $this->submit()->assertCreated()->assertExactJson([]);

        $this->assertDatabaseCount('users', 1);
        $this->assertSame('My panel', app(PanelSettings::class)->get('userapp.name'));
        $this->assertAuthenticatedAs(User::query()->firstOrFail());

        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080')
            // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
            ->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue:540 (user.email)
            ->assertJsonPath('user.email', 'ada@example.com');
    }

    #[TestWith(['name', "abc\u{0}\u{202E}evil", 'The name cannot contain control, text-direction or invisible characters.'])]
    #[TestWith(['email', "owner\u{0}@example.com", 'The email field must be a valid email address.'])]
    #[TestWith(['email', "owner\u{202E}@example.com", 'The email field must be a valid email address.'])]
    #[TestWith(['email', "owner\u{200B}@example.com", 'The email field must be a valid email address.'])]
    public function test_characters_that_do_not_show_are_refused_in_the_owners_name_and_email(string $field, string $value, string $message): void
    {
        // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the error message)
        $this->submit([$field => $value])->assertStatus(422)->assertExactJson(['message' => $message, 'errors' => [$field => [$message]]]);

        $this->assertDatabaseCount('users', 0);
        $this->assertNull(app(PanelSettings::class)->get('userapp.name'));
    }

    public function test_without_a_stateful_origin_it_answers_400_and_creates_no_user(): void
    {
        // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the error message)
        $this->submit(stateful: false)->assertStatus(400)->assertJsonStructure(['message']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_400_says_the_request_named_no_page(): void
    {
        config(['app.url' => 'https://outbound.example.com']);

        // CA: src/frontend/client-area/src/views/wizard/wizard.api.ts:27 (the setup call)
        $response = $this->postJson('https://panel.example.net/api/community/setup', $this->body());

        // CA reads: src/frontend/client-area/src/views/wizard/wizard.api.ts:27 (the error message; app_url, opened_at and origin are for scripts)
        $response->assertStatus(400)
            ->assertJsonPath('app_url', 'https://outbound.example.com')
            ->assertJsonPath('opened_at', 'https://panel.example.net')
            ->assertJsonPath('origin', null)
            ->assertJsonPath('message', 'The request did not say which page sent it (no Origin or Referer header), so the panel cannot start a login session for it.'
                .' Finish the setup in a browser at https://outbound.example.com.');
    }

    public function test_the_400_names_the_page_when_a_browser_got_no_session(): void
    {
        // Not reachable through the panel's own middleware (the reached host is stateful for a same-origin page), so drop it.
        $this->withoutMiddleware(AddPanelUrlToStatefulDomains::class);
        config(['app.url' => 'https://outbound.example.com', 'sanctum.stateful' => ['localhost']]);

        // CA: src/frontend/client-area/src/views/wizard/wizard.api.ts:27 (the setup call)
        $response = $this->withHeader('Referer', 'https://panel.example.net/wizard/general-config')
            ->postJson('https://panel.example.net/api/community/setup', $this->body());

        // CA reads: src/frontend/client-area/src/views/wizard/steps/PanelAlphaConnectStep.vue:189 (the error message; origin is for scripts)
        $response->assertStatus(400)
            ->assertJsonPath('origin', 'https://panel.example.net')
            ->assertJsonPath('message', 'The panel could not start a login session for the page at https://panel.example.net (the request reached the panel as https://panel.example.net).'
                .' Open the panel at https://outbound.example.com and try again.');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_finishes_on_a_private_address_with_the_images_stateful_list(): void
    {
        // The installer sets no SANCTUM_STATEFUL_DOMAINS, so backend/.env keeps
        // .env.example's localhost-only list; APP_URL is the host's private address, opened in a browser there.
        config([
            'sanctum.stateful' => ['localhost', 'localhost:9080', 'localhost:9081', TestNetwork::LOOPBACK, TestNetwork::LOOPBACK.':9080', TestNetwork::LOOPBACK.':9081'],
            'app.url' => 'https://'.TestNetwork::PRIVATE_10,
        ]);

        // CA: src/frontend/client-area/src/views/wizard/wizard.api.ts:27 (the setup call, from the private address the browser opened)
        $this->withHeader('Origin', 'https://'.TestNetwork::PRIVATE_10)
            ->postJson('https://'.TestNetwork::PRIVATE_10.'/api/community/setup', $this->body())
            ->assertCreated();

        $this->assertDatabaseCount('users', 1);
        $this->assertAuthenticatedAs(User::query()->firstOrFail());
    }

    public function test_it_finishes_on_the_address_the_panel_was_reached_at(): void
    {
        // APP_URL is the NAT'd host's outbound address; the browser opened the panel on its own address.
        config(['app.url' => 'https://outbound.example.com']);

        // CA: src/frontend/client-area/src/views/wizard/wizard.api.ts:27 (the setup call, from the address the browser opened)
        $this->withHeader('Origin', 'https://panel.example.net')
            ->postJson('https://panel.example.net/api/community/setup', $this->body())
            ->assertCreated();

        $this->assertDatabaseCount('users', 1);
        $this->assertAuthenticatedAs(User::query()->firstOrFail());
    }

    public function test_a_second_call_answers_409(): void
    {
        $this->submit()->assertCreated();
        // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the 409 status)
        $this->submit(['email' => 'other@example.com'])->assertStatus(409)->assertJsonStructure(['message']);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_double_submit_that_lost_its_session_to_the_first_answers_409(): void
    {
        // Laravel skips CSRF under PHPUnit; the setup's 419 needs the real check.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        // Before the setup a token that does not match is still a 419.
        $this->withHeader('X-CSRF-TOKEN', 'not-the-token')->submit()->assertStatus(419);
        $this->assertDatabaseCount('users', 0);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:220
        $this->get('/api/csrf-cookie');
        $token = (string) $this->app['session.store']->token();
        $this->withHeader('X-CSRF-TOKEN', $token)->submit()->assertCreated();

        // The second click carries the token of the session the first one's login replaced.
        $this->withHeader('X-CSRF-TOKEN', $token)->submit()
            // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the 409 status)
            ->assertStatus(409)
            ->assertExactJson(['message' => 'The setup is already done.']);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_a_held_lock_answers_409(): void
    {
        $lock = Cache::lock('community:first-user', 30);
        $this->assertTrue($lock->get());

        try {
            $this->submit()->assertStatus(409);
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_invalid_input_answers_422(): void
    {
        $this->submit(['password' => 'weak', 'password_confirmation' => 'weak'])
            // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the validation errors)
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->submit(['password_confirmation' => 'Different-Password1!'])
            // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the validation errors)
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->submit(['email' => 'not-an-email'])
            // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the validation errors)
            ->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_server_name_with_control_or_text_direction_characters_answers_422(): void
    {
        foreach (["hunt\u{0}evil", "hunt\u{202E}evil"] as $name) {
            $this->submit(['server_name' => $name])
                // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the validation errors)
                ->assertStatus(422)->assertJsonValidationErrors('server_name');
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_is_refused_after_a_failed_first_user_creation(): void
    {
        $this->markFirstUserCreationFailed();

        // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the error message)
        $this->submit()->assertStatus(409)->assertJsonPath(
            'message',
            'The first account could not be created from PANELALPHA_USER_EMAIL and PANELALPHA_USER_PASSWORD. '
                .'Fix them and restart the panel, or run `php artisan users:create` on the server.',
        );
        // The gate runs before the body validation, like the other 409s.
        $this->submit(['email' => 'not-an-email', 'password' => 'weak', 'password_confirmation' => 'weak'])->assertStatus(409);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_the_refusal_ends_once_an_account_exists(): void
    {
        $this->markFirstUserCreationFailed();
        User::factory()->create();

        // CA reads: src/frontend/client-area/src/views/wizard/general-config-submit.ts:54 (the 409 status)
        $this->submit()->assertStatus(409)->assertJsonPath('message', 'The setup is already done.');

        $this->assertDatabaseCount('users', 1);
    }

    private function markFirstUserCreationFailed(): void
    {
        $marker = storage_path('framework/testing/first-user-failed-'.bin2hex(random_bytes(4)));
        config(['community.first_user_failed_marker' => $marker]);
        file_put_contents($marker, '');
        $this->beforeApplicationDestroyed(fn () => @unlink($marker));
    }

    public function test_the_sixth_call_within_a_minute_answers_429(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->submit(['email' => 'bad'])->assertStatus(422);
        }

        $this->submit(['email' => 'bad'])->assertStatus(429);
    }

    public function test_it_is_a_404_outside_single_user_mode(): void
    {
        $this->bindMultiUserEdition([]);

        $this->submit()->assertNotFound();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_an_invalid_body_does_not_mask_the_gates(): void
    {
        $invalid = ['email' => 'not-an-email', 'password' => 'weak', 'password_confirmation' => 'weak'];

        $this->submit($invalid, stateful: false)->assertStatus(400);

        $this->submit()->assertCreated();
        $this->submit($invalid)->assertStatus(409);

        $this->bindMultiUserEdition([]);
        $this->submit($invalid)->assertNotFound();
    }

    public function test_a_guard_that_cannot_log_in_creates_no_user(): void
    {
        $factory = \Mockery::mock(AuthFactory::class);
        $factory->shouldReceive('guard')->andReturn(\Mockery::mock(Guard::class));
        $this->app->instance(AuthFactory::class, $factory);

        $this->withoutExceptionHandling();
        $this->expectException(\LogicException::class);

        try {
            $this->submit();
        } finally {
            $this->assertDatabaseCount('users', 0);
        }
    }

    public function test_the_route_is_named_after_the_package(): void
    {
        $route = Route::getRoutes()->getByName('community.setup.store');

        $this->assertNotNull($route);
        $this->assertSame('api/community/setup', $route->uri());
        $this->assertContains('POST', $route->methods());
        $this->assertNotContains('auth', $route->gatherMiddleware());
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Auth\PendingUserActions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use PanelAlpha\ApiKeys\Gate\RouteCall;
use PanelAlpha\ClientArea\Http\Middleware\RefusePendingUserAction;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiTokens;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * What a signed-in user must do first (old
 * `EnforceUserActionMiddleware`, dev-api app/Http/Middleware/
 * EnforceUserActionMiddleware.php, on every user route group).
 *
 * Contract:
 * - `password_change_required`: every user route answers 403 "Access denied.
 *   Please change your password." except `PUT /user/password`; `/home` still
 *   answers (and says so), and the change lifts it;
 * - an admin-forced 2FA deadline (`two_factor_required_at`) that passed with
 *   2FA off: 403 "Access denied. Please enable Two-Factor Authentication."
 *   except the 2FA setup routes and the password confirmation they ask for;
 *   `/home` `two_factor_auth_required` is true; confirming 2FA lifts it;
 * - before the deadline nothing is held;
 * - a user's REST key (the Client Area route, signed in by the key gate),
 *   MCP key (refused at `<panel>/mcp`) and the route an MCP tool runs
 *   in-process are held the same way, for either action.
 */
final class PendingUserActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A session (Sanctum stateful): the 2FA setup keeps its secret there.
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    public function test_a_user_who_must_change_the_password_may_only_change_it(): void
    {
        $user = User::factory()->create(['password' => 'old-password', 'password_change_required' => true]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/shared/session/login-redirect.ts:112 (password_change_required)
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('user.password_change_required', true);
        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56 (the error message)
        $this->actingAs($user)->getJson('/api/notifications')
            ->assertForbidden()
            ->assertJsonPath('message', PendingUserActions::CHANGE_PASSWORD);
        // A Client Area route outside ClientAreaRoutes::group().
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:15 (`.get("/labels")`)
        // CA reads: src/frontend/client-area/src/entities/label/ui/InstanceLabels.vue:232 (the error message)
        $this->actingAs($user)->getJson('/api/labels')
            ->assertForbidden()
            ->assertJsonPath('message', PendingUserActions::CHANGE_PASSWORD);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:13
        $this->actingAs($user)->putJson('/api/user/password', [
            'current_password' => 'old-password',
            'password' => 'New-Password1!',
            'password_confirmation' => 'New-Password1!',
        ])->assertOk();

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        $this->actingAs($user->fresh())->getJson('/api/notifications')->assertOk();
        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:15 (`.get("/labels")`)
        $this->actingAs($user->fresh())->getJson('/api/labels')->assertOk();
    }

    public function test_a_passed_two_factor_deadline_allows_only_the_two_factor_setup(): void
    {
        $user = User::factory()->create(['password' => 'old-password']);
        $user->forceFill(['two_factor_required_at' => Carbon::now()->subMinute()])->save();
        config(['auth.require_password_for_2fa' => false]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/shared/session/login-redirect.ts:120 (two_factor_auth_required)
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('user.two_factor_auth_required', true);
        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56 (the error message)
        $this->actingAs($user)->getJson('/api/notifications')
            ->assertForbidden()
            ->assertJsonPath('message', PendingUserActions::ENABLE_TWO_FACTOR);
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)->putJson('/api/user/edit', ['first_name' => 'Jane'])
            ->assertForbidden();

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:18
        $this->actingAs($user)->postJson('/api/user/two-factor-authentication')->assertOk();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:22
        $this->actingAs($user)->getJson('/api/user/two-factor-qr-code')->assertOk();
        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:27
        $this->actingAs($user)->getJson('/api/user/two-factor-secret-key')->assertOk();
        // CA: src/frontend/client-area/src/entities/project/ui/secrets/secret.api.ts:21 (the CA's call is commented out; the route is kept)
        $this->actingAs($user)->getJson('/api/user/confirmed-password-status')->assertOk();

        // Confirming 2FA (Fortify's event) meets the requirement.
        $user->forceFill(['two_factor_confirmed_at' => Carbon::now()])->save();
        event(new TwoFactorAuthenticationConfirmed($user));

        $this->assertNull($user->fresh()->two_factor_required_at);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/shared/session/login-redirect.ts:120 (two_factor_auth_required)
        $this->actingAs($user->fresh())->getJson('/api/home')->assertJsonPath('user.two_factor_auth_required', false);
        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        $this->actingAs($user->fresh())->getJson('/api/notifications')->assertOk();
    }

    public function test_nothing_is_held_before_the_deadline(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['two_factor_required_at' => Carbon::now()->addDay()])->save();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/shared/session/login-redirect.ts:120 (two_factor_auth_required)
        $this->actingAs($user)->getJson('/api/home')->assertJsonPath('user.two_factor_auth_required', false);
        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21
        $this->actingAs($user)->getJson('/api/notifications')->assertOk();
    }

    public function test_a_users_keys_and_the_routes_an_mcp_tool_runs_are_held_for_either_action(): void
    {
        // A key's call, not the browser's: no session.
        $this->flushHeaders();
        config(['sanctum.stateful' => []]);
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $rest = (string) app(UserApiTokens::class)->create($user, UserApiKind::REST, 'CI', null, null)['plain_text_token'];
        $mcp = (string) app(UserApiTokens::class)->create($user, UserApiKind::MCP, 'Claude', null, null)['plain_text_token'];

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21 (`Api.get("/notifications")`; here a REST client with its key)
        $this->getJson('/api/notifications', ['Authorization' => 'Bearer '.$rest])->assertOk();
        $this->app['auth']->forgetGuards();

        foreach ([
            PendingUserActions::CHANGE_PASSWORD => ['password_change_required' => true, 'two_factor_required_at' => null],
            PendingUserActions::ENABLE_TWO_FACTOR => ['password_change_required' => false, 'two_factor_required_at' => Carbon::now()->subMinute()],
        ] as $message => $state) {
            $user->forceFill($state)->save();

            // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:21 (`Api.get("/notifications")`; here a REST client with its key)
            $this->getJson('/api/notifications', ['Authorization' => 'Bearer '.$rest])
                ->assertForbidden()
                // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:56 (the error message)
                ->assertJsonPath('message', $message);
            $this->app['auth']->forgetGuards();

            // CA: src/frontend/client-area/src/entities/api-access/api-access.api.ts:31 (new: an AI client calls the panel's MCP server with its key)
            $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'project_list', 'arguments' => new \stdClass]], [
                'Authorization' => 'Bearer '.$mcp,
                'Accept' => 'application/json, text/event-stream',
            ])
                ->assertForbidden()
                // CA reads: src/frontend/client-area/src/entities/api-access/ui/ApiTokenModal.vue:448 (new: the JSON-RPC error an MCP client shows)
                ->assertJsonPath('error.message', $message);
            $this->app['auth']->forgetGuards();

            // A tool runs its Client Area route in-process, past the key gate: the route's own `user-action` holds it too.
            $routeCall = app(RouteCall::class)->call('web', $user->fresh(), 'GET', '/api/notifications', [], null);
            $this->assertSame([403, $message], [$routeCall->getStatusCode(), RouteCall::data($routeCall)['message'] ?? null]);
        }

        // No call reached an Engine.
        Http::assertNothingSent();
    }

    public function test_every_signed_in_user_route_carries_the_check(): void
    {
        $missing = [];
        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            // The Admin Area's own routes, Community's owner settings (no admin sets
            // the flags there) and the read-only Go catalog are no user routes of
            // the old group; the MCP OAuth consent, under Community's prefix in
            // every edition, is one.
            if (! in_array('auth', $middleware, true) || ! str_starts_with($route->uri(), 'api/')
                || preg_match('#^api/(admin|go)(/|$)|^api/community(/(?!mcp-oauth/)|$)#', $route->uri()) === 1) {
                continue;
            }
            if (! in_array('user-action', $middleware, true) && ! in_array(RefusePendingUserAction::class, $middleware, true)) {
                $missing[] = $route->methods()[0].' '.$route->uri();
            }
        }

        // `/logout` and the broadcast auth stay open, as the old routes outside the group did.
        $this->assertSame(['POST api/logout'], array_values(array_diff($missing, ['GET api/broadcasting/auth', 'POST api/broadcasting/auth'])));
    }
}

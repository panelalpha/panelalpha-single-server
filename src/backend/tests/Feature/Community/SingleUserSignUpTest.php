<?php

namespace Tests\Feature\Community;

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Access\ClientLimit;
use PanelAlpha\ClientArea\Access\ClientLimitReached;
use PanelAlpha\ClientArea\Projects\WorkingTreeDirtyException;
use Tests\TestCase;

/**
 * Community has exactly one user, the owner the first-run setup makes. Its
 * plan has no `multiple_clients`, so a sign-up is
 * refused with the 409 `single_user_panel` a paid panel on the same plan
 * answers, not a 404, and the login page offers none.
 */
class SingleUserSignUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_up_is_refused_with_the_one_user_403(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:353 (body built at :65-72)
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (the error list)
        $this->postJson('/api/register', ['email' => 'second@example.com', 'password' => 'Str0ng!Passw0rd'])
            ->assertStatus(409)
            ->assertJsonPath('error_type', ClientLimitReached::ERROR_TYPE)
            ->assertJsonPath('errors.0.0', ClientLimitReached::MESSAGE);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:302 (body :97)
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (the error list)
        $this->postJson('/api/verify-code', ['code' => '1234'])
            ->assertStatus(409)
            ->assertJsonPath('error_type', ClientLimitReached::ERROR_TYPE);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:308
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (any error)
        $this->postJson('/api/resend-code')
            ->assertStatus(409)
            ->assertJsonPath('error_type', ClientLimitReached::ERROR_TYPE);

        $this->assertSame(['owner@example.com'], User::query()->pluck('email')->all());
    }

    public function test_a_refused_sign_up_is_not_logged_as_an_error(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);
        Log::spy();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:353 (body built at :65-72)
        $this->postJson('/api/register', ['email' => 'second@example.com', 'password' => 'Str0ng!Passw0rd'])
            // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (the error list)
            ->assertStatus(409);

        Log::shouldNotHaveReceived('error');
    }

    /**
     * The same expected-refusal report() on the Git pull's dirty-tree answer.
     */
    public function test_a_dirty_working_tree_refusal_is_not_logged_as_an_error(): void
    {
        Log::spy();

        $this->app->make(ExceptionHandler::class)->report(new WorkingTreeDirtyException);

        Log::shouldNotHaveReceived('error');
    }

    /**
     * Before the setup too: the setup, not a sign-up, makes the owner.
     */
    public function test_sign_up_is_refused_before_the_setup_as_well(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:353 (body built at :65-72)
        // CA reads: src/frontend/client-area/src/views/auth/RegisterView.vue:323 (the error list)
        $this->postJson('/api/register', ['email' => 'first@example.com', 'password' => 'Str0ng!Passw0rd'])
            ->assertStatus(409)
            ->assertJsonPath('error_type', ClientLimitReached::ERROR_TYPE);

        $this->assertSame(0, User::query()->count());
    }

    public function test_the_login_page_offers_no_sign_up(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:426 (registration_enabled)
        $this->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('app.registration_enabled', false);
    }

    public function test_the_one_place_is_the_first_user(): void
    {
        $limit = app(ClientLimit::class);
        $this->assertFalse($limit->multipleClients());
        $this->assertFalse($limit->signUpOpen());
        $this->assertTrue($limit->allowsAnother());

        User::factory()->create(['email' => 'owner@example.com']);

        $this->assertFalse($limit->allowsAnother());
        $this->expectException(ClientLimitReached::class);
        $limit->ensureAnother();
    }
}

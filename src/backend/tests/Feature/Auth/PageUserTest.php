<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RefuseOtherPageUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A page opened for one user does not act on another who signed in to the same
 * browser since: its calls name the user it was loaded for.
 */
final class PageUserTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeader('Origin', 'http://'.TestNetwork::LOOPBACK.':9080');
    }

    public function test_a_save_from_a_page_of_another_user_is_refused_and_changes_nothing(): void
    {
        $pageUser = User::factory()->create();
        $signedIn = User::factory()->create(['last_name' => 'Second']);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($signedIn)->withHeader(RefuseOtherPageUser::HEADER, (string) $pageUser->id)
            ->putJson('/api/user/edit', ['first_name' => 'Page', 'last_name' => 'First'])
            ->assertConflict()
            // CA reads: src/frontend/client-area/src/shared/api/client.ts:100 (`code`)
            ->assertJsonPath('code', RefuseOtherPageUser::CODE);
        $this->assertSame('Second', $signedIn->fresh()?->last_name);

        // The refusal comes before the project lookup, whose 404 would leave the page as it is.
        // CA: src/frontend/client-area/src/shared/api/client.ts:26 (every call of an open project page)
        $this->actingAs($signedIn)->getJson('/api/projects/999')->assertConflict();
    }

    public function test_the_pages_own_user_and_a_call_without_the_header_are_served(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $id = $this->actingAs($user)->getJson('/api/home')->assertOk()->json('user.id');
        $this->assertSame($user->id, $id);

        // CA: src/frontend/client-area/src/views/account/profile/account.api.ts:46
        $this->actingAs($user)->withHeader(RefuseOtherPageUser::HEADER, (string) $id)
            ->putJson('/api/user/edit', ['first_name' => 'Ann', 'last_name' => 'Lee'])
            ->assertOk();
    }

    /** The StyleManager saves as the admin who opened the page with "login as user". */
    public function test_a_route_of_another_guard_is_checked_against_the_client_area_user(): void
    {
        config(['auth.guards.staff' => ['driver' => 'session', 'provider' => 'users']]);
        Route::middleware(['api', 'auth:staff'])->put('/api/staff-save', static fn (): array => ['saved' => true]);
        $staff = User::factory()->create();
        $client = User::factory()->create();
        $other = User::factory()->create();

        // CA: src/frontend/client-area/src/views/style-manager/style-manager.api.ts:11 (such a route of the paid editions)
        $this->actingAs($staff, 'staff')->actingAs($client, 'web')->withHeader(RefuseOtherPageUser::HEADER, (string) $client->id)
            ->putJson('/api/staff-save')->assertOk();

        // CA: src/frontend/client-area/src/views/style-manager/style-manager.api.ts:11
        // CA reads: src/frontend/client-area/src/shared/api/client.ts:100 (`code`)
        $this->withHeader(RefuseOtherPageUser::HEADER, (string) $other->id)
            ->putJson('/api/staff-save')->assertConflict()->assertJsonPath('code', RefuseOtherPageUser::CODE);
    }
}

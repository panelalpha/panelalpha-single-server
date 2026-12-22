<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Labels\LabelService;
use Tests\TestCase;

/**
 * Two label creates of one user at once would both count the labels before
 * either inserts and go over the limit together, so they take turns.
 */
class LabelCreateLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_create_waits_for_the_users_other_create_and_then_gives_up(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $user = User::factory()->create();
        $other = Cache::lock('client-area:labels:'.$user->id, 60);
        $this->assertTrue($other->get());

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $response = $this->actingAs($user)->postJson('/api/labels', ['title' => 'Shop', 'color' => '#ff0000']);

        $response->assertStatus(409);
        $this->assertSame([LabelService::BUSY], $response->json('errors.title'));
        $this->assertDatabaseCount('labels', 0);
    }

    public function test_another_users_create_does_not_wait(): void
    {
        $user = User::factory()->create();
        $this->assertTrue(Cache::lock('client-area:labels:'.User::factory()->create()->id, 60)->get());

        // CA: src/frontend/client-area/src/entities/label/labels.api.ts:26
        $this->actingAs($user)->postJson('/api/labels', ['title' => 'Shop', 'color' => '#ff0000'])->assertOk();

        $this->assertDatabaseCount('labels', 1);
    }
}

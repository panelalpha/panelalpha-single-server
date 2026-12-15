<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Deleting a notification that is not the caller's (an unknown id, one already
 * deleted) answers 404 like the other id-scoped deletes, instead of a success
 * that cannot be told from a real delete.
 */
class NotificationDeleteUnknownTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_an_unknown_or_already_deleted_notification_is_a_404(): void
    {
        $user = User::factory()->create();
        $notification = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'user.instance.redeploy_finished',
            'data' => ['type' => 'user.instance.redeploy_finished', 'enabled' => true],
            'read_at' => null,
        ]);
        $this->actingAs($user);

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:36
        $this->deleteJson('/api/notifications/00000000-0000-0000-0000-000000000000')
            ->assertNotFound()
            // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:49 (no error body is read; the CA fires and forgets)
            ->assertJsonPath('message', 'Notification not found.');

        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:36
        $this->deleteJson("/api/notifications/{$notification->id}")->assertOk();
        $this->assertDatabaseMissing('notifications', ['id' => $notification->id]);

        // The second delete of the same id finds nothing.
        // CA: src/frontend/client-area/src/app/shell/notifications/notifications.api.ts:36
        $this->deleteJson("/api/notifications/{$notification->id}")->assertNotFound();
    }
}

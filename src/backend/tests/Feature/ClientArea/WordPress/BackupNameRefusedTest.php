<?php

namespace Tests\Feature\ClientArea\WordPress;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A backup has no name: the Engine keeps a note only, and the list answers
 * `name: null` for every backup. A `name` sent with a new backup is refused,
 * and nothing is backed up.
 */
final class BackupNameRefusedTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_backup_sent_with_a_name_is_refused_and_not_started(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        Queue::fake();
        Http::fake([
            // Defensive (not an Engine shape): any Engine call is a failure of the refusal
            'engine.example.com/api/*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
            // CA: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131 (an API client that names the backup)
            ->postJson("/api/projects/{$application->id}/wordpress/backups", [
                'backupDirectory' => true,
                'backupDatabase' => true,
                'name' => 'Before the update',
                'note' => 'Kept',
            ])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/entities/project/instance-backups.api.ts:131 (the error)
            ->assertJsonValidationErrors(['name']);

        Http::assertNotSent(static fn (HttpRequest $request): bool => $request->method() === 'POST');
        Queue::assertNothingPushed();
    }
}

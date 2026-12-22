<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A log the panel cannot write (a full disk, a file `artisan` made as root)
 * loses its line and leaves the answer alone.
 */
final class UnwritableLogTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    public function test_a_refusal_the_panel_cannot_log_keeps_its_answer(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        // Nobody can open a directory for writing, root included.
        config(['logging.default' => 'stack', 'logging.channels.stack.channels' => ['single'], 'logging.channels.single.path' => storage_path()]);
        Log::forgetChannel('stack');
        Log::forgetChannel('single');

        // Engine: core/app/Http/Controllers/UserController.php:1413 -> UserController::deleteProject (a busy project is refused as it stands)
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(['message' => "Project 'site1' is busy: deploy task 3 is running."], 409)]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-row-actions.ts:575
            ->deleteJson("/api/projects/{$application->id}", ['confirm' => true])
            ->assertStatus(409)
        // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts:604 (the error alert)
            ->assertJsonPath('message', 'The project is busy with another operation. Please try again later.');
    }
}

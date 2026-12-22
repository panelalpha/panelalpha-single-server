<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PanelAlpha\ClientArea\Support\EngineText;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * A redeploy from an archive the Engine cannot use names the field the request
 * sent, and answers the same whether a file outside the project exists or not.
 */
final class RedeployArchivePathTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function refusals(): array
    {
        return [
            'a missing archive' => ['Archive not found: /home/site1/project/link.zip'],
            'a link to a file outside the project' => ['Archive path is outside the user home directory.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_an_archive_that_is_not_in_the_project_is_not_found(string $refusal): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind', 'deploy_source' => 'archive']]);
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:757 -> rebuild (422 on zip_path)
            'engine.example.com/api/projects/site1/rebuild' => Http::response(['message' => $refusal, 'errors' => ['zip_path' => [$refusal]]], 422),
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> index (nothing runs; the deploy list alike)
            'engine.example.com/api/*' => Http::response(['data' => []]),
        ]);

        $answer = $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:16
            ->postJson("/api/projects/{$application->id}/redeploy", ['remote_filepath' => 'project/link.zip'])
            ->assertStatus(422);

        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55
        $this->assertSame(['message' => EngineText::ARCHIVE_NOT_FOUND, 'errors' => ['remote_filepath' => [EngineText::ARCHIVE_NOT_FOUND]]], $answer->json());
    }
}

<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Projects\RunState;
use Tests\TestCase;

/**
 * The Engine refuses an archive its own tool cannot read with one sentence
 * followed by that tool's raw output (`unzip said: [corrupt.zip]
 * End-of-central-directory signature not found ... zipinfo: ...`). The output
 * names the archive by its own name, not a path, so the leak check does not
 * catch it; the customer gets the plain sentence instead.
 */
class UnreadableArchiveTextTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const ENGINE_TEXT = 'Could not read corrupt.zip: the file is empty, damaged or not a .zip archive. Create the .zip archive again and upload it. unzip said: [corrupt.zip] End-of-central-directory signature not found. Either this file is not a zipfile, or it constitutes one disk of a multi-part archive. zipinfo: cannot find zipfile directory in one of corrupt.zip or corrupt.zip.zip, and cannot find corrupt.zip.ZIP, period.';

    private const SENTENCE = 'The archive is empty, damaged or not a .zip or .tar.gz archive. Create the archive again and upload it.';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_a_files_install_of_an_unreadable_archive_warns_without_the_tool_output(): void
    {
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
        Http::fake(['engine.example.com/api/projects/*/deploys*' => Http::response(['data' => []])]);
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'corruptzip', ['details' => [
            'template' => 'dind',
            'deployment_status' => 'failed',
            'error' => self::ENGINE_TEXT,
        ]]);

        $this->assertSame(['The installation failed: '.self::SENTENCE], RunState::warnings($application));
    }

    public function test_unzip_of_an_unreadable_archive_is_refused_without_the_tool_output(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);

        // Engine: core/app/Http/Controllers/User/FileController.php:252 -> files/unzip (FileManager::assertArchiveIsSafe, 422 on zip_path)
        Http::fake(['engine.example.com/api/projects/site1/files/unzip' => Http::response([
            'message' => self::ENGINE_TEXT,
            'errors' => ['zip_path' => [self::ENGINE_TEXT]],
        ], 422)]);

        $response = $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:184
            ->postJson("/api/file-manager/unzip/{$application->id}", [
                'disk' => 'local',
                'path' => 'public_html/corrupt.zip',
                'folder' => null,
            ])
            ->assertStatus(422);

        $this->assertStringContainsString(self::SENTENCE, (string) $response->getContent());
        $this->assertStringNotContainsString('unzip said', (string) $response->getContent());
        $this->assertStringNotContainsString('zipinfo', (string) $response->getContent());
    }
}

<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An Engine that refuses a write the quota stopped as a field error (`disk_quota_exceeded`) gets the same answer as
 * one that answers it as a 400: the files not uploaded are named, and it is a warning when earlier files were written,
 * so the browser refreshes the folder that holds them.
 */
class FileManagerUploadQuotaRefusalTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string QUOTA_TEXT = "The project has reached its disk space or file limit, so the file was not written: free some space or raise the project's limits.";

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @return array<string, array{list<string>, int, string, string}>
     */
    public static function uploadsStoppedByTheQuota(): array
    {
        return [
            'nothing written' => [
                ['b.bin'],
                0,
                'error',
                "Not uploaded: b.bin. The project's disk quota is full: delete files you no longer need, then upload again.",
            ],
            'after a file was written' => [
                ['a.txt', 'b.bin', 'c.txt'],
                1,
                'warning',
                "Not uploaded: b.bin, c.txt. The project's disk quota is full: delete files you no longer need, then upload again.",
            ],
        ];
    }

    /**
     * @param  list<string>  $names
     */
    #[DataProvider('uploadsStoppedByTheQuota')]
    public function test_an_upload_the_quota_stopped_names_the_files_not_uploaded(array $names, int $accepted, string $status, string $message): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $uploads = 0;
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            'engine.example.com/api/projects/site1/files/upload' => function () use (&$uploads, $accepted) {
                // Engine: core/app/System/Project/FileManager.php:293 -> a write the quota stopped (ProblemException 422, disk_quota_exceeded)
                return ++$uploads <= $accepted ? Http::response(['success' => true]) : Http::response([
                    'message' => self::QUOTA_TEXT,
                    'errors' => ['path' => [self::QUOTA_TEXT]],
                    'problems' => [['field' => 'path', 'code' => 'disk_quota_exceeded', 'message' => self::QUOTA_TEXT]],
                ], 422);
            },
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:137
            ->call('POST', "/api/file-manager/upload/{$application->id}", ['disk' => 'local', 'path' => 'public_html', 'overwrite' => '0', 'names' => $names], [], [
                'files' => array_map(static fn (string $name) => UploadedFile::fake()->createWithContent($name, 'x'), $names),
            ])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:107
            ->assertJsonPath('result.status', $status)
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', $message);

        $this->assertSame($accepted + 1, $uploads);
    }
}

<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Hosting\FileNameLock;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * An upload that finds the disk full says so wherever it ran out: in PHP's temporary copy or in the Engine's.
 */
class FileManagerUploadDiskFullTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const string NOT_STORED = 'The server could not store the uploaded file, so nothing was saved: its disk may be full, or the file is too large. Try again later or contact your hosting provider.';

    public function test_a_file_php_had_no_room_for_is_refused_as_one(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        $file = new UploadedFile((string) tempnam(sys_get_temp_dir(), 'up'), 'five.bin', null, UPLOAD_ERR_CANT_WRITE, true);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:139
            ->call('POST', "/api/file-manager/upload/{$application->id}", ['path' => 'public_html', 'names' => ['five.bin']], [], ['files' => [$file]], ['HTTP_ACCEPT' => 'application/json'])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:57
            ->assertJsonPath('message', self::NOT_STORED);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:151
            ->call('POST', "/api/file-manager/update-file/{$application->id}", ['path' => 'public_html', 'name' => 'five.bin'], [], ['file' => $file], ['HTTP_ACCEPT' => 'application/json'])
            ->assertUnprocessable()
// CA reads: src/frontend/client-area/src/shared/api/error-message.ts:57
            ->assertJsonPath('message', self::NOT_STORED);
    }

    public function test_a_file_the_engine_had_no_room_to_stage_is_named_as_a_full_disk(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user);
        Http::fake([
            // Engine: core/app/System/Project/FileManager.php:319 -> writeStagedAsUser(), answered as a 400 {message}
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['message' => 'Cannot stage the file contents'], 400),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:139
            ->call('POST', "/api/file-manager/upload/{$application->id}", ['path' => 'public_html', 'overwrite' => '1', 'names' => ['five.bin']], [], ['files' => [UploadedFile::fake()->createWithContent('five.bin', 'x')]], ['HTTP_ACCEPT' => 'application/json'])
            ->assertOk()
// CA reads: src/frontend/client-area/src/views/hosting/file-manager/file-manager.store.ts:132
            ->assertJsonPath('result.message', "Not uploaded: five.bin. The server's disk is full: try again later or contact your hosting provider.");
    }

    public function test_a_lock_the_full_disk_keeps_does_not_replace_the_answer(): void
    {
        $lock = \Mockery::mock(Lock::class);
        $lock->shouldReceive('release')->once()->andThrow(new QueryException('sqlite', 'delete from cache_locks', [], new \RuntimeException('database or disk is full')));

        FileNameLock::release($lock);
    }
}

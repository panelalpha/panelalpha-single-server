<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Projects\StagedArchive;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Deleting the archive a deploy was staged from. The Engine removes an archive
 * itself once its deploy has read it, so the panel's delete after such a deploy
 * finds nothing there.
 */
class StagedArchiveTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const ARCHIVE = 'project/.panelalpha-upload/site.zip';

    public function test_an_archive_the_engine_already_removed_is_not_reported(): void
    {
        $application = $this->syncedApplication(User::factory()->create());
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:124 -> remove (a missing path)
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['message' => 'Invalid path'], 404),
        ]);
        Exceptions::fake();

        StagedArchive::delete($application, self::ARCHIVE);

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/projects/site1/files/remove')
            && $request['path'] === self::ARCHIVE);
        Exceptions::assertNothingReported();
    }

    public function test_an_archive_the_engine_could_not_remove_is_reported(): void
    {
        $application = $this->syncedApplication(User::factory()->create());
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:130 -> remove (any other failure)
            'engine.example.com/api/projects/site1/files/remove' => Http::response(['message' => 'Permission denied'], 400),
        ]);
        Exceptions::fake();

        StagedArchive::delete($application, self::ARCHIVE);

        Exceptions::assertReported(EngineRequestException::class);
    }
}

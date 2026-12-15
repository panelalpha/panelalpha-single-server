<?php

namespace Tests\Feature\ClientArea\UserApi;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\ClientArea\UserApi\UserApiDocument;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The REST reference of the two archive uploads describes the body the routes
 * read: the archive itself, not the tools' `content_base64`.
 */
final class UserApiUploadDocumentTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function operation(string $operationId): array
    {
        $document = (array) json_decode(app(UserApiDocument::class)->json(), true, flags: JSON_THROW_ON_ERROR);
        foreach ((array) $document['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (($operation['operationId'] ?? null) === $operationId) {
                    return $operation;
                }
            }
        }

        $this->fail("No operation {$operationId}.");
    }

    public function test_the_archive_uploads_document_a_multipart_form_with_the_archive_as_a_file(): void
    {
        $required = [
            'project_files_upload' => ['service_id', 'domain_id', 'filename', 'file'],
            'project_deploy_upload' => ['filename', 'file'],
        ];
        foreach ($required as $operationId => $fields) {
            $content = $this->operation($operationId)['requestBody']['content'];
            $this->assertSame(['multipart/form-data'], array_keys($content), $operationId);
            $schema = $content['multipart/form-data']['schema'];
            $this->assertArrayNotHasKey('content_base64', $schema['properties'], $operationId);
            $this->assertSame('binary', $schema['properties']['file']['format'], $operationId);
            $this->assertSame($fields, $schema['required'], $operationId);
        }
    }

    public function test_upload_files_takes_the_documented_multipart_form(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        $application->forceFill(['onboarding_files_at' => now()])->save();
        $sentBody = null;

        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:149 -> FileController::mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:665 -> FileController::upload
            'engine.example.com/api/projects/site1/files/upload' => function ($request) use (&$sentBody) {
                $sentBody = $request->body();

                // Engine: core/app/Http/Controllers/User/FileController.php:665 -> FileController::upload
                return Http::response(['success' => true]);
            },
        ]);

        $archive = UploadedFile::fake()->createWithContent('site.zip', "PK\x03\x04multipart-zip");

        // Every field in the form, as the reference describes it (`-F service_id=… -F file=@site.zip`).
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:492
        $this->actingAs($user)
            ->call('POST', '/api/projects/upload-files', [
                'service_id' => VirtualService::ID,
                'domain_id' => $application->id,
                'filename' => 'site.zip',
            ], [], ['file' => $archive], ['HTTP_ACCEPT' => 'application/json'])
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:492
            ->assertJsonPath('remote_filepath', 'project/.panelalpha-upload/site.zip');

        $this->assertIsString($sentBody);
        $this->assertStringContainsString("PK\x03\x04multipart-zip", $sentBody);
    }
}

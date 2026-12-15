<?php

namespace Tests\Feature\ClientArea\Gaps;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectService;
use PanelAlpha\ClientArea\Projects\StagingService;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The server half of the places where the Client Area form and the server
 * disagree. The green tests pin what the server does today; the red tests state
 * what the user is told or promised. The project delete needs its final
 * confirmation and removes the files and databases whatever else is sent.
 */
class ServerContractMismatchTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private function application(User $user): Application
    {
        $application = $this->syncedApplication($user, 'site1', ['details' => ['template' => 'dind']]);
        // The deploy guard reads the newest deploy; nothing runs.
        $this->fakeEngineDeploys('site1');
        // The upload guard reads the project's active Engine tasks: none.
        // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index
        Http::fake(['engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]])]);

        return $application;
    }

    public function test_delete_sends_the_engine_call_when_both_acknowledgements_are_given(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1229 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", ['remove_data' => true, 'remove_database' => true, 'confirm' => true])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/projects/site1'));
    }

    /**
     * The dialog's final confirmation is required: a delete without it is
     * refused and nothing reaches the Engine.
     *
     * @return array<string, array{array<string, bool|null>, list<string>}>
     */
    public static function refusedAcknowledgementsProvider(): array
    {
        return [
            'confirmation missing' => [['remove_data' => true, 'remove_database' => true], ['confirm']],
            'confirmation cleared' => [['remove_data' => true, 'remove_database' => true, 'confirm' => false], ['confirm']],
            'confirmation null' => [['remove_data' => true, 'remove_database' => true, 'confirm' => null], ['confirm']],
            'nothing sent' => [[], ['confirm']],
        ];
    }

    /**
     * @param  array<string, bool|null>  $flags
     * @param  list<string>  $fields
     */
    #[DataProvider('refusedAcknowledgementsProvider')]
    public function test_delete_without_all_acknowledgements_is_refused(array $flags, array $fields): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1229 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", $flags)
            ->assertStatus(422)
// CA reads: src/frontend/client-area/src/views/onboarding/git-deploy.ts:63
            ->assertJsonValidationErrors($fields);

        $this->assertStringContainsString('files and databases', (string) $response->json("errors.{$fields[0]}.0"));
        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
        $this->assertDatabaseHas('applications', ['id' => $application->id]);
    }

    /**
     * The Engine delete has no keep option (`UserController::destroy` removes
     * everything), so the old "Remove Data" / "Remove Database" options mean
     * nothing: left out, cleared or set, the confirmed delete removes the
     * project with its files and databases on the Engine.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function ignoredDataFlagsProvider(): array
    {
        return [
            'left out' => [[]],
            'both cleared' => [['remove_data' => false, 'remove_database' => false]],
            'both set' => [['remove_data' => true, 'remove_database' => true]],
            'both null' => [['remove_data' => null, 'remove_database' => null]],
            'any other value' => [['remove_data' => '0', 'remove_database' => 'yes']],
        ];
    }

    /**
     * @param  array<string, mixed>  $flags
     */
    #[DataProvider('ignoredDataFlagsProvider')]
    public function test_a_confirmed_delete_removes_the_data_whatever_the_old_options_say(array $flags): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/UserController.php:1229 -> UserController::destroy
        Http::fake(['engine.example.com/api/projects/site1' => Http::response(null, 204)]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:557
            ->deleteJson("/api/projects/{$application->id}", $flags + ['confirm' => true])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/api/projects/site1'));
        $this->assertDatabaseMissing('applications', ['id' => $application->id]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function offeredButRefusedFilesProvider(): array
    {
        return [
            'sql dump' => ['dump.sql'],
            'plain tar' => ['site.tar'],
            'rar' => ['site.rar'],
            'bare gzip' => ['site.gz'],
        ];
    }

    #[DataProvider('offeredButRefusedFilesProvider')]
    public function test_upload_accepts_only_zip_and_tar_gz_archive_names(string $filename): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=".rawurlencode($filename), [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
            ], 'bytes')
            ->assertStatus(422);

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/files/upload'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedArchiveProvider(): array
    {
        return [
            'zip' => ['site.zip', "PK\x03\x04bytes"],
            'tar.gz' => ['site.tar.gz', "\x1f\x8b\x08\x00bytes"],
            // The short name of a .tar.gz, which the Engine unpacks the same way (`UploadedArchive::formatOf()`).
            'tgz' => ['site.tgz', "\x1f\x8b\x08\x00bytes"],
            'upper case' => ['SITE.ZIP', "PK\x03\x04bytes"],
        ];
    }

    #[DataProvider('acceptedArchiveProvider')]
    public function test_upload_accepts_a_zip_or_tar_gz_archive(string $filename, string $body): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:152 -> FileController::mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:706 -> FileController::upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=".rawurlencode($filename), [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
            ], $body)
            ->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/projects/site1/files/upload'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tooShortDomainProvider(): array
    {
        return [
            'one letter top level' => ['a.c'],
            'no top level' => ['abc'],
            'a single letter' => ['a'],
        ];
    }

    #[DataProvider('tooShortDomainProvider')]
    public function test_a_domain_shorter_than_four_characters_is_refused_by_the_server(string $domain): void
    {
        $user = User::factory()->create();
        $this->application($user);

        try {
            app(DomainValidation::class)->assertAvailable($user, $domain);
            $this->fail('A domain of fewer than four characters must be refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['Invalid domain name.'], $e->errors()['domain']);
        }
    }

    public function test_the_shortest_valid_domain_has_four_characters(): void
    {
        $user = User::factory()->create();
        $this->application($user);

        app(DomainValidation::class)->assertAvailable($user, 'a.io');

        $this->addToAssertionCount(1);
    }

    public function test_the_upload_limit_is_checked_per_file_not_for_the_sum_of_the_request(): void
    {
        config(['client-area.upload_max_bytes' => 1048576]);
        $user = User::factory()->create();
        $application = $this->application($user);

        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:54 -> files/exists
            'engine.example.com/api/projects/site1/files/exists*' => Http::response(['exists' => false]),
            // Engine: core/app/Http/Controllers/User/FileController.php:706 -> files/upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
        ]);

        // Two files of 700 KB: each is under the 1 MB limit, the sum is not.
        // The form blocks the sum (`fm-upload.ts:13-20`); the server does not.
        $files = [
            UploadedFile::fake()->create('a.bin', 700),
            UploadedFile::fake()->create('b.bin', 700),
        ];

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:137
            ->post("/api/file-manager/upload/{$application->id}", ['path' => 'public_html', 'files' => $files, 'names' => ['a.bin', 'b.bin']], ['Accept' => 'application/json'])
            ->assertOk();
    }

    public function test_a_file_over_the_limit_is_refused(): void
    {
        config(['client-area.upload_max_bytes' => 1048576]);
        $user = User::factory()->create();
        $application = $this->application($user);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/file-manager/file-manager.api.ts:137
            ->post("/api/file-manager/upload/{$application->id}", [
                'path' => 'public_html',
                'files' => [UploadedFile::fake()->create('big.bin', 2048)],
                'names' => ['big.bin'],
            ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_create_domain_forwards_the_aliases_the_form_never_sends(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        // Engine: core/app/Http/Controllers/User/DomainController.php:282 -> domains store
        Http::fake(['engine.example.com/api/projects/site1/domains*' => Http::response(['data' => ['id' => 1]])]);

        $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", [
                'domain' => 'shop.example.com',
                'type' => 'addon',
                'aliases' => ['www.shop.example.com'],
            ])
            ->assertOk();

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/domains')
            && $request['aliases'] === ['www.shop.example.com']);
    }

    public function test_create_domain_refuses_the_alias_type(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);

        $response = $this->actingAs($user)
// CA: src/frontend/client-area/src/views/hosting/hosting.api.ts:71
            ->postJson("/api/server-accounts/{$application->id}/domains", ['domain' => 'shop.example.com', 'type' => 'alias']);

        $response->assertStatus(422);
        $this->assertArrayHasKey('type', $response->json('errors'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function userTextProvider(): array
    {
        return [
            'cannot create staging from staging' => [StagingService::CANNOT_CREATE_FROM_STAGING],
            'project already has a staging' => [StagingService::ALREADY_HAS_STAGING],
            'cannot retry installation' => [StagingService::CANNOT_RETRY],
            'import without a domain' => [WordPressImportService::NO_DOMAIN_FOR_IP],
        ];
    }

    /**
     * The product calls them projects; the user sees "instance".
     *
     * @see src/packages/client-area/src/Projects/StagingService.php:35,38,41
     * @see src/packages/client-area/src/Projects/WordPressImportService.php:75
     */
    #[Group('known-bug')]
    #[DataProvider('userTextProvider')]
    public function test_user_texts_say_project_not_instance(string $text): void
    {
        $this->assertStringNotContainsStringIgnoringCase('instance', $text);
    }

    /**
     * @see src/packages/client-area/src/Projects/ProjectService.php:130
     */
    #[Group('known-bug')]
    public function test_deleting_a_project_with_a_staging_says_project_not_instance(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Application::query()->create([
            'engine_id' => $application->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'active',
            'staging_of_id' => $application->id,
        ]);

        try {
            app(ProjectService::class)->delete($application->fresh());
            $this->fail('A project with a staging must not be deleted.');
        } catch (ValidationException $e) {
            $this->assertStringNotContainsStringIgnoringCase('instance', $e->errors()[0][0]);
        }
    }
}

<?php

namespace Tests\Feature\ClientArea\Gaps;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PanelAlpha\ClientArea\Events\ClientAreaNotificationRequested;
use PanelAlpha\ClientArea\Events\ImportStatusChanged;
use PanelAlpha\ClientArea\Http\Presenters\WordPress\ImportDetailsPresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\StartWordPressImportJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Projects\WordPressImportService;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\VirtualService;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineConnection;
use PanelAlpha\EngineClient\EngineFeatures;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * WordPressImportService paths `Import/WordPressImportTest` does not reach:
 * the address check, a start recorded with the retired manual method, a
 * cancel or retry the Engine refuses, the clean-up on delete and the
 * wp-admin test's failures on either kind of Engine.
 */
class WordPressImportServiceGapsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    private const SITE = 'https://www.blog.example.org';

    private function service(): WordPressImportService
    {
        return app(WordPressImportService::class);
    }

    /** An Engine that installs PanelAlpha Migrator on the old site itself. */
    private function configureMigratorEngine(): void
    {
        $this->configureEngine();
        EngineFeatures::remember(app(EngineResolver::class)->forEngine(EngineConnection::DEFAULT_ID), [
            'features' => [EngineFeatures::WORDPRESS_MIGRATION_DIRECTORY_PLUGIN],
        ]);
    }

    /**
     * @param  array<string, mixed>  $import
     */
    private function importedApplication(array $import = []): Application
    {
        $application = $this->syncedApplication(User::factory()->create(), 'blogexampl', ['domain' => 'blog.example.org']);
        WordPressImport::query()->create($import + [
            'application_id' => $application->id,
            'engine_migration_id' => 7,
            'method' => WordPressImport::METHOD_WP_ADMIN,
            'source_url' => self::SITE,
            'status' => 'running',
            'engine_status' => ['status' => 'running'],
        ]);

        return $application->fresh();
    }

    public function test_a_start_recorded_with_the_manual_method_fails_without_an_engine_call(): void
    {
        $application = $this->importedApplication([
            'engine_migration_id' => null,
            'method' => WordPressImport::METHOD_MANUAL_PLUGIN,
            'status' => WordPressImport::STARTING,
            'engine_status' => null,
            'source' => ['url' => self::SITE, 'method' => WordPressImport::METHOD_MANUAL_PLUGIN, 'source_token' => str_repeat('a', 64)],
        ]);
        Event::fake([ImportStatusChanged::class, ClientAreaNotificationRequested::class]);
        Http::fake();

        (new StartWordPressImportJob($application->id))->handle();

        $import = $application->wordpressImport()->firstOrFail();
        $this->assertSame(WordPressImport::FAILED, $import->status);
        $this->assertSame(WordPressImportService::MANUAL_RETIRED, $import->error);
        Event::assertDispatched(ClientAreaNotificationRequested::class, fn (ClientAreaNotificationRequested $e) => $e->message === WordPressImportService::MANUAL_RETIRED);
        Http::assertNothingSent();
    }

    public function test_cancel_answers_false_when_the_engine_refuses(): void
    {
        $application = $this->importedApplication();

        // Engine: core/app/Http/Controllers/WordpressMigrationController.php:401 -> cancel (Engine 5xx)
        Http::fake(['engine.example.com/api/wordpress/migrations/7/cancel' => Http::response(['message' => 'boom'], 500)]);

        $this->assertFalse($this->service()->cancel($application));
        $this->assertSame('running', $application->wordpressImport()->firstOrFail()->status);
    }

    public function test_retry_of_an_import_the_engine_never_got_and_that_did_not_fail_is_refused(): void
    {
        Queue::fake();
        $application = $this->importedApplication(['engine_migration_id' => null, 'status' => WordPressImport::STARTING, 'engine_status' => null]);

        $this->assertFalse($this->service()->retry($application));
        Queue::assertNotPushed(StartWordPressImportJob::class);
    }

    public function test_retry_answers_false_when_the_engine_is_busy_with_the_import(): void
    {
        $application = $this->importedApplication(['status' => WordPressImport::FAILED]);

        // Engine: core/app/Http/Controllers/WordpressMigrationController.php:360 -> resume (409 busy)
        Http::fake(['engine.example.com/api/wordpress/migrations/7/resume' => Http::response(['message' => 'busy'], 409)]);

        $this->assertFalse($this->service()->retry($application));
    }

    public function test_retry_rethrows_an_engine_failure_that_is_not_a_conflict(): void
    {
        $application = $this->importedApplication(['status' => WordPressImport::FAILED]);

        // Engine: core/app/Http/Controllers/WordpressMigrationController.php:360 -> resume (Engine 5xx)
        Http::fake(['engine.example.com/api/wordpress/migrations/7/resume' => Http::response(['message' => 'boom'], 500)]);

        $this->expectException(EngineRequestException::class);

        $this->service()->retry($application);
    }

    public function test_forget_goes_on_when_the_engine_refuses_the_cancel(): void
    {
        $application = $this->importedApplication();

        // Engine: core/app/Http/Controllers/WordpressMigrationController.php:401 -> cancel (Engine 5xx)
        Http::fake(['engine.example.com/api/wordpress/migrations/7/cancel' => Http::response(['message' => 'boom'], 500)]);

        $this->service()->forget($application);

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/wordpress/migrations/7/cancel'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string, bool}>
     */
    public static function adminFailureProvider(): array
    {
        return [
            'the old wordpress-migrator, newer Engine' => [['ok' => false, 'error_type' => 'plugin_outdated', 'message' => 'x'], 'plugin_outdated', true],
            'the old wordpress-migrator, older Engine' => [['ok' => false, 'error_type' => 'plugin_outdated', 'message' => 'x'], 'plugin_outdated', false],
            'any other answer keeps the Engine text' => [['ok' => false, 'error_type' => 'unreachable', 'message' => 'Could not connect to the source.'], 'Could not connect to the source.', true],
            'a private server address is the operator\'s to fix' => [['ok' => false, 'error_type' => 'engine_address_private', 'message' => "This engine's IPv4 address ".TestNetwork::private(5).' is not a public address, so the source site cannot send the transfer to it. Set EGRESS_ALLOW_PRIVATE.'], EngineText::IMPORT_UNREACHABLE, true],
            'a certificate that did not verify hides the cURL text' => [['ok' => false, 'error_type' => 'tls', 'message' => 'cURL error 60: SSL certificate problem: self-signed certificate (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)'], WordPressImportService::CANNOT_CONNECT, true],
        ];
    }

    /**
     * Either kind of Engine runs the wp-admin import; neither is sent the
     * manual method.
     *
     * @param  array<string, mixed>  $answer
     */
    #[DataProvider('adminFailureProvider')]
    public function test_a_wp_admin_failure_is_told_in_the_panels_words(array $answer, string $message, bool $migratorEngine): void
    {
        $migratorEngine ? $this->configureMigratorEngine() : $this->configureEngine();
        $expected = $message === 'plugin_outdated' ? trans(WordPressImportService::PLUGIN_OUTDATED) : $message;

        // Engine: core/app/Http/Controllers/WordpressMigrationController.php:190 -> test
        Http::fake(['engine.example.com/api/wordpress/migrations/test' => Http::response($answer)]);

        $result = $this->service()->testConnection(User::factory()->create(), new HostingService(VirtualService::ID, VirtualService::PLAN_NAME), [
            'url' => self::SITE,
            'username' => 'admin',
            'password' => 'secret',
            'using_admin_login_credentials' => false,
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('error', $result['error_type']);
        $this->assertSame($expected, $result['message']);
        $this->assertSame($answer['error_type'], $result['reason']);
        Http::assertSent(fn ($request): bool => $request['method'] === 'wp_admin' && ! isset($request['source_token']));
    }

    public function test_import_details_skip_an_engine_step_without_a_name(): void
    {
        $application = $this->importedApplication(['engine_status' => [
            'status' => 'running',
            'steps' => [['status' => 'completed'], ['name' => 'create_project', 'status' => 'completed']],
        ]]);

        $details = app(ImportDetailsPresenter::class)->present($application->wordpressImport()->firstOrFail());

        $this->assertCount(1, $details['steps']);
    }
}

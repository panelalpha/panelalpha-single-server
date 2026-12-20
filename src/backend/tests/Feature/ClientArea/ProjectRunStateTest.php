<?php

namespace Tests\Feature\ClientArea;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Contracts\ServiceStatusGate;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Projects\RunState;
use PanelAlpha\ClientArea\Support\EngineText;
use Tests\TestCase;

/**
 * An application that runs but did not come up cleanly: the Engine finishes
 * its deploy as `partial` with warnings and keeps `app.status = live`. The
 * project's `status` stays its suspension state, which the lists filter and
 * sort on; `display_status` and `status_warnings` say what the panel shows.
 */
class ProjectRunStateTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * The details of a crash-looping app (Engine `persistPartialSuccess()`,
     * System/Project/Deployment/DindDeployMechanics.php:438-446; the findings
     * of System/Project/Dind/AppHealth.php:1839-1848), with a sentence from an
     * older Engine and one that names a home path.
     *
     * @return array<string, mixed>
     */
    private function partialDetails(): array
    {
        return [
            'template' => 'dind',
            'deployment_status' => 'partial',
            'deployment_warnings' => [
                ['code' => 'app_not_answering', 'message' => 'The application started but did not answer on any port it publishes.', 'hints' => []],
                'The app container restarted 5 times.',
                ['code' => 'app_error_check', 'message' => 'open /home/shop1/.incoming/app.env: no such file', 'hints' => []],
                ['code' => 'empty', 'message' => '  '],
            ],
        ];
    }

    public function test_an_active_project_whose_deploy_finished_partial_runs_with_errors(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop1', ['details' => $this->partialDetails()]);

        $warnings = [
            'The application started but did not answer on any port it publishes.',
            'The app container restarted 5 times.',
            'open '.EngineText::REDACTED_PATH.': no such file',
        ];

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/views/account/tasks/use-free-tasks.ts:85 (the list item; the 2.X CA reads display_status and status_warnings in src/entities/project/instance-resource.ts)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.0.status_warnings', $warnings);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/views/account/services/use-service-projects.ts:42 (the project page)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.status_warnings', $warnings);
    }

    /**
     * A suspended service's sites answer 503 through the webserver, which the Engine's health check reports as a
     * partial deploy; the suspension banner already says why.
     */
    public function test_a_project_of_a_suspended_service_does_not_run_with_errors(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop1', ['details' => $this->partialDetails()]);
        $this->app->instance(ServiceStatusGate::class, new class($application->id) implements ServiceStatusGate
        {
            public function __construct(private readonly int $refused) {}

            public function projectRefusal(Application $application): ?string
            {
                return $application->id === $this->refused ? 'Service suspended' : null;
            }

            public function serviceRefusal(Authenticatable $user, int $serviceId): ?string
            {
                return null;
            }
        });

        // CA: src/frontend/client-area/src/views/projects/instances.api.ts:70
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the list item; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.display_status', 'active')
            ->assertJsonPath('data.0.status_warnings', []);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3?: string}>
     */
    public static function otherStates(): array
    {
        return [
            'a clean deploy' => ['active', ['template' => 'dind', 'deployment_status' => 'success', 'deployment_warnings' => []], 'active'],
            'no deploy outcome yet' => ['active', ['template' => 'dind'], 'active'],
            'a failed redeploy' => ['active', ['template' => 'dind', 'deployment_status' => 'failed', 'deployed_before' => true], 'active'],
            'a failed redeploy the Engine lists as failed' => ['active', ['template' => 'dind', 'deployment_status' => 'failed', 'deployed_before' => true, 'error' => 'Build failed.'], 'active', 'failed'],
            'a retry of a failed install that is running' => ['active', ['template' => 'dind', 'deployment_status' => 'failed', 'error' => 'container site1 is not running'], 'active', 'building'],
            'a running app' => ['active', ['template' => 'dind', 'deployment_status' => 'success', 'deployment_warnings' => []], 'active', 'live'],
            // A redeploy cut short after a clean one: the version before still serves.
            'a redeploy cut short after a clean deploy' => ['active', ['template' => 'dind', 'deployment_status' => 'success', 'deployment_warnings' => []], 'active', 'failed'],
            'a suspended project the Engine finds down' => ['suspended', ['template' => 'dind', 'deployment_status' => 'success'], 'suspended', 'down'],
            // Suspension wins: the app is stopped, so its last deploy says nothing now.
            'a suspended project' => ['suspended', ['template' => 'dind', 'deployment_status' => 'partial', 'deployment_warnings' => ['Nothing answers.']], 'suspended'],
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherStates')]
    public function test_every_other_project_shows_its_own_status_and_no_warnings(string $status, array $details, string $expected, ?string $app = null): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $this->syncedApplication($user, 'site1', ['status' => $status, 'details' => $details] + ($app === null ? [] : ['app' => ['status' => $app]]));

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/views/account/tasks/use-free-tasks.ts:85 (the list item)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.status', $status)
            ->assertJsonPath('data.0.display_status', $expected)
            ->assertJsonPath('data.0.status_warnings', []);
    }

    /**
     * The Engine's certificate warning (`Lib/Domains/PublicUrl.php::certificateWarning()`)
     * as a finding and as a sentence: NAT hosts and fresh installs before
     * Let's Encrypt serve such certificates for every project.
     *
     * @return array<string, array{list<mixed>}>
     */
    public static function certificateOnlyWarnings(): array
    {
        return [
            'a finding' => [[
                ['code' => 'certificate_refused', 'message' => 'https://fresh7.example.test is served a certificate browsers will refuse (self_signed). A trusted one can be requested once the name resolves to this host.', 'domain' => 'fresh7.example.test'],
            ]],
            'a sentence from a list that sends sentences only' => [[
                'https://fresh7.example.test is served a certificate browsers will refuse (self_signed, issued by fresh7). A trusted one can be requested once the name resolves to this host.',
            ]],
        ];
    }

    /**
     * @param  list<mixed>  $warnings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('certificateOnlyWarnings')]
    public function test_a_certificate_warning_alone_does_not_make_a_project_run_with_errors(array $warnings): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'fresh7', ['details' => [
            'template' => 'dind',
            'deployment_status' => 'partial',
            'deployment_warnings' => $warnings,
        ]]);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/views/account/tasks/use-free-tasks.ts:85 (the list item)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.display_status', 'active')
            ->assertJsonPath('data.0.status_warnings', []);

        $this->assertSame('active', RunState::displayStatus($application));
        $this->assertSame([], RunState::warnings($application));
    }

    public function test_a_fault_next_to_a_certificate_warning_runs_with_errors_and_lists_only_the_fault(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop2', ['details' => [
            'template' => 'dind',
            'deployment_status' => 'partial',
            'deployment_warnings' => [
                ['code' => 'app_database_unreachable', 'message' => 'The application is running but cannot reach its database.'],
                ['code' => 'certificate_refused', 'message' => 'https://shop2.example.test is served a certificate browsers will refuse (self_signed).'],
            ],
        ]]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:230 (the project page)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.status_warnings', ['The application is running but cannot reach its database.']);
    }

    public function test_a_partial_deploy_without_readable_warnings_still_runs_with_errors(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop3', ['details' => [
            'template' => 'dind',
            'deployment_status' => 'partial',
            'deployment_warnings' => [],
        ]]);

        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application));
        $this->assertSame([], RunState::warnings($application));
    }

    public function test_a_clean_redeploy_ends_the_running_with_errors_state(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop1', ['details' => $this->partialDetails()]);
        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application));

        // The next sync brings what Engine `markDeploySucceeded()` writes: success with an empty list (Models/User.php).
        $application->forceFill(['engine_payload' => array_replace($application->engine_payload ?? [], [
            'details' => ['template' => 'dind', 'deployment_status' => 'success', 'deployment_warnings' => []],
        ])])->save();
        $application->refresh();

        $this->assertSame('active', RunState::displayStatus($application));
        $this->assertSame([], RunState::warnings($application));
    }

    /**
     * An install whose container was killed: the Engine keeps the project
     * (`System/Project/Deployment/FailureRetention.php`) with the deploy's
     * error and lists its app as failed, while the project's `status` stays
     * `active`. Nothing serves the site.
     */
    public function test_an_active_project_whose_install_failed_runs_with_errors_and_names_the_cause(): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'qa661wp2', [
            'details' => ['template' => 'dind', 'deployment_status' => 'failed', 'error' => "container qa661wp2 is not running\nsee the deploy log"],
            'app' => ['status' => 'failed'],
        ]);
        $warnings = ['The installation failed: container qa661wp2 is not running'];

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/views/account/tasks/use-free-tasks.ts:85 (the list item)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.0.status_warnings', $warnings);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/views/account/services/use-service-projects.ts:42 (the project page)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.status_warnings', $warnings);
    }

    /**
     * A reboot cut the project's first deploy: the Engine closed it as failed
     * in its deploy log and lists the app as failed, but the project itself
     * kept no outcome (no `deployment_status`, no error).
     */
    public function test_a_first_deploy_a_reboot_cut_short_shows_as_a_failed_install(): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'huntrarch3', [
            'details' => ['template' => 'dind'],
            'app' => ['status' => 'failed'],
        ]);

        // CA: src/frontend/client-area/src/views/projects/instances.api.ts:70
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the list item; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.0.status_warnings', [RunState::INSTALL_FAILED]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the project page; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.status_warnings', [RunState::INSTALL_FAILED])
            // CA reads: src/frontend/client-area/src/entities/project/instance-resource.ts:545 (async_status.installation)
            ->assertJsonPath('data.async_status.installation', 'failed');
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function failedInstallErrors(): array
    {
        return [
            'no error recorded' => [null, RunState::INSTALL_FAILED],
            'an empty error' => ["  \n", RunState::INSTALL_FAILED],
            'an error that names a home path' => ['open /home/shop9/.incoming/app.env: no such file', 'The installation failed: open '.EngineText::REDACTED_PATH.': no such file'],
            // A reboot cut the clone; git's progress line is not the reason.
            'a clone cut off by a restart' => ["Cloning into '/home/shop9/project'...\npa-root: account-container.exec: the root broker closed the connection", RunState::INSTALL_FAILED],
            'a clone that failed with a reason' => ["Cloning into '/home/shop9/project'...\nfatal: Remote branch nope not found in upstream origin", 'The installation failed: fatal: Remote branch nope not found in upstream origin'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failedInstallErrors')]
    public function test_the_warning_of_a_failed_install_is_safe_for_the_customer(mixed $error, string $warning): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop9', ['details' => array_filter(
            ['template' => 'dind', 'deployment_status' => 'failed', 'error' => $error],
            static fn (mixed $value): bool => $value !== null,
        )]);

        $this->assertSame(RunState::RUNNING_WITH_ERRORS, RunState::displayStatus($application));
        $this->assertSame([$warning], RunState::warnings($application));
    }

    /**
     * A project that deployed cleanly whose container is gone later: the
     * Engine's host sample that saw every running container did not see it
     * (`Lib/Project/ProjectOverview.php::status()`), and the site answers 502.
     */
    public function test_an_active_project_whose_app_the_engine_finds_down_runs_with_errors(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop4', [
            'details' => ['template' => 'dind', 'deployment_status' => 'success', 'deployment_warnings' => []],
            'app' => ['status' => 'down'],
        ]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/views/account/services/use-service-projects.ts:42 (the project page)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.display_status', RunState::RUNNING_WITH_ERRORS)
            ->assertJsonPath('data.status_warnings', [RunState::NOT_RUNNING]);

        // The next sync after the container is back.
        $application->forceFill(['engine_payload' => array_replace($application->engine_payload ?? [], ['app' => ['status' => 'live']])])->save();
        $application->refresh();

        $this->assertSame('active', RunState::displayStatus($application));
        $this->assertSame([], RunState::warnings($application));
    }

    public function test_a_down_app_with_a_partial_deploy_lists_the_cause_first_and_the_faults_after(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'shop5', [
            'details' => [
                'template' => 'dind',
                'deployment_status' => 'partial',
                'deployment_warnings' => [
                    ['code' => 'app_not_answering', 'message' => 'The application started but did not answer on any port it publishes.'],
                    ['code' => 'certificate_refused', 'message' => 'https://shop5.example.test is served a certificate browsers will refuse (self_signed).'],
                ],
            ],
            'app' => ['status' => 'down'],
        ]);

        $this->assertSame([
            RunState::NOT_RUNNING,
            'The application started but did not answer on any port it publishes.',
        ], RunState::warnings($application));
    }

    /**
     * A project whose hosting account the server refused (a control-panel
     * server answers it as the Engine answers a failed create: `status`
     * `failed`, `details.deployment_status = failed` and the server's
     * `error`): it shows as failed, with the server's reason, not as a
     * project still being made.
     */
    public function test_a_project_whose_create_failed_shows_failed_with_the_reason(): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'pacpfail', [
            'status' => 'failed',
            'details' => ['server_type' => 'cpanel', 'deployment_status' => 'failed', 'error' => 'The domain “pacpfail.example.com” may not be created because a DNS zone already exists for the domain, “example.com”.'],
        ]);
        $warnings = ['The installation failed: The domain “pacpfail.example.com” may not be created because a DNS zone already exists for the domain, “example.com”.'];

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the list item; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'failed')
            ->assertJsonPath('data.0.display_status', RunState::FAILED)
            ->assertJsonPath('data.0.status_warnings', $warnings);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the project page; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects/'.$application->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.display_status', RunState::FAILED)
            ->assertJsonPath('data.status_warnings', $warnings);
    }

    /**
     * A staging whose copy failed keeps the reason its watcher learned (the
     * Engine drops the failed destination), in the panel's words: a path
     * the server named is not shown.
     */
    public function test_a_failed_staging_copy_shows_its_reason(): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $parent = $this->syncedApplication($user, 'site1');
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $parent->id,
            'staging_create_failed_at' => now(),
            'staging_create_error' => "Error: This does not seem to be a WordPress installation. The used path is: /home/site1/public_html/staging.site1.example.com/\nsecond line",
        ]);

        // CA: src/frontend/client-area/src/entities/project/project-limits.api.ts:10
        // CA reads: src/frontend/client-area/src/entities/project/run-state.ts:14 (the project page; `status_warnings` at :19)
        $this->actingAs($user)->getJson('/api/projects/'.$staging->id)
            ->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.display_status', RunState::FAILED)
            ->assertJsonPath('data.status_warnings', ['The staging copy failed: '.EngineText::NOT_WORDPRESS]);

        $staging->forceFill(['staging_create_error' => null])->save();

        $this->assertSame([RunState::STAGING_FAILED], RunState::warnings($staging->fresh() ?? $staging));
    }

    /**
     * WP-CLI's "wp-config.php not found" of a live site without one reads as
     * the panel's sentence, without WP-CLI's prefix or hint.
     */
    public function test_a_failed_staging_copy_without_wp_config_reads_one_plain_sentence(): void
    {
        $this->fakeNoDeploys();
        $user = User::factory()->create();
        $parent = $this->syncedApplication($user, 'site1');
        $staging = Application::query()->create([
            'engine_id' => $parent->engine_id,
            'engine_username' => 'site1-staging',
            'domain' => 'staging.site1.example.com',
            'status' => 'failed',
            'staging_of_id' => $parent->id,
            'staging_create_failed_at' => now(),
            'staging_create_error' => "Error: 'wp-config.php' not found.\nEither create one manually or use `wp config create`.",
        ]);

        $this->assertSame(['The staging copy failed: '.EngineText::WP_CONFIG_MISSING], RunState::warnings($staging));
    }

    /**
     * A failed project whose WordPress install failed names the install's
     * reason; one the panel knows no reason for lists none.
     */
    public function test_a_failed_project_lists_its_failed_install_and_nothing_it_does_not_know(): void
    {
        $user = User::factory()->create();
        $application = $this->syncedApplication($user, 'site2', ['status' => 'failed', 'details' => ['server_type' => 'plesk']]);

        $this->assertSame(RunState::FAILED, RunState::displayStatus($application));
        $this->assertSame([], RunState::warnings($application));

        WordPressInstall::query()->create([
            'application_id' => $application->id,
            'status' => WordPressInstall::FAILED,
            'params' => [],
            'error' => 'The hosting plan is not set. Select a hosting plan in the server settings.',
        ]);

        $this->assertSame(
            ['The installation failed: The hosting plan is not set. Select a hosting plan in the server settings.'],
            RunState::warnings($application->fresh() ?? $application),
        );
    }

    /**
     * The Client Area reads a failed install's newest deploy to tell a retry
     * apart (`DeployState::installation()`); the Engine has none listed here.
     */
    private function fakeNoDeploys(): void
    {
        // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
        Http::fake(['engine.example.com/api/projects/*/deploys*' => Http::response(['data' => []])]);
    }
}

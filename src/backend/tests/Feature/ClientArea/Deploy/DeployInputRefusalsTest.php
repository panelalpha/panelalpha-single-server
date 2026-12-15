<?php

namespace Tests\Feature\ClientArea\Deploy;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\VirtualService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * Deploy calls an API client makes right after creating a project, or with a careless argument.
 */
final class DeployInputRefusalsTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function application(User $user, array $details = ['template' => 'dind']): Application
    {
        $this->configureEngine();
        // Engine: core/app/Http/Controllers/UserController.php:122 -> UserController::listAll
        Http::fake(['engine.example.com/api/projects/all*' => Http::response(['data' => [
            $this->engineProject(10, 'site1', ['details' => $details]),
        ]])]);

        // CA: src/frontend/client-area/src/entities/project/project-options.api.ts:37
        $this->actingAs($user)->getJson('/api/projects')->assertOk();

        return Application::query()->where('engine_username', 'site1')->firstOrFail();
    }

    public function test_a_project_the_engine_has_not_described_yet_reaches_the_engine(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        // The row the panel creates with the project: no Engine payload until the next sync.
        $application->forceFill(['engine_payload' => null])->save();

        Http::fake([
            // Engine: core/app/Http/Controllers/User/DeployLogController.php:140 -> DeployLogController::cancel
            'engine.example.com/api/projects/site1/deploy-cancel' => Http::response(['data' => ['cancelled' => true]]),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index
            'engine.example.com/api/projects/site1/deploys*' => Http::response(['data' => []]),
        ]);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-deploy-logs.api.ts:62
            ->postJson("/api/projects/{$application->id}/deploy-cancel")
            ->assertOk()
            ->assertJsonPath('data.cancelled', true);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-deploy-logs.api.ts:47
            ->getJson("/api/projects/{$application->id}/deploy-logs")
            ->assertOk();
    }

    public function test_a_classic_project_is_still_refused_up_front(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user, ['template' => 'wordpress']);

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/entities/project/instance-deploy-logs.api.ts:62
            ->postJson("/api/projects/{$application->id}/deploy-cancel")
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/use-deploy-logs.ts:359 (message)
            ->assertJsonPath('message', 'Deploys can be cancelled for container projects only.');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'deploy-cancel'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedFilenames(): array
    {
        return [
            'folder part' => ['a/b.zip', 'The filename field format is invalid.'],
            'backslash folder part' => ['a\\b.zip', 'The filename field format is invalid.'],
            'parent' => ['../b.zip', 'The filename field format is invalid.'],
            'empty stem' => ['.zip', 'The filename field must have a non-empty name.'],
        ];
    }

    #[DataProvider('refusedFilenames')]
    public function test_the_redeploy_upload_refuses_a_name_with_a_folder_or_no_stem(string $filename, string $message): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake();

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
        $this->actingAs($user)
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=".rawurlencode($filename), [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
            ], "PK\x03\x04zip")
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/entities/project/use-issue-resolve.ts:55 (errors group loop)
            ->assertJsonPath('errors.filename.0', $message);

        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/files/'));
    }

    public function test_the_redeploy_upload_keeps_a_browser_file_name(): void
    {
        $user = User::factory()->create();
        $application = $this->application($user);
        Http::fake([
            // Engine: core/app/Http/Controllers/User/FileController.php:149 -> FileController::mkdir
            'engine.example.com/api/projects/site1/files/mkdir' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/FileController.php:665 -> FileController::upload
            'engine.example.com/api/projects/site1/files/upload' => Http::response(['success' => true]),
            // Engine: core/app/Http/Controllers/User/DeployHistoryController.php:39-42 -> index (nothing runs)
            'engine.example.com/api/projects/site1/deploys' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/TaskController.php:91 -> TaskController::index (no active task of the project)
            'engine.example.com/api/tasks*' => Http::response(['data' => [], 'meta' => ['last_page' => 1, 'total' => 0]]),
        ]);

        // CA: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
        $this->actingAs($user)
            ->call('POST', "/api/projects/{$application->id}/deploy/upload?filename=".rawurlencode('my site (1).zip'), [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
            ], "PK\x03\x04zip")
            ->assertOk()
        // CA reads: src/frontend/client-area/src/entities/project/instance-files.api.ts:7
            ->assertJson(['remote_filepath' => 'project/.panelalpha-upload/my site (1).zip']);
    }

    public function test_the_deploy_names_a_missing_service_and_a_files_deploy_without_its_project(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();

        foreach ([-1, 9999] as $serviceId) {
            $this->actingAs($user)
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
                ->postJson('/api/projects/deploy', ['service_id' => $serviceId, 'source_type' => 'git', 'repo_url' => 'https://github.com/acme/site'])
                ->assertNotFound()
            // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:519 (message)
                ->assertExactJson(['message' => 'Not found']);
        }

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            ->postJson('/api/projects/deploy', ['service_id' => VirtualService::ID, 'source_type' => 'files'])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding.store.ts:519
            ->assertJsonValidationErrors('domain_id');

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function refusedEnvVars(): array
    {
        $notAMap = 'The env vars must be an object that maps each name to its value, such as {"APP_ENV": "production"}.';
        $engineSets = static fn (string $name): string => "{$name} is a name the Engine sets itself for the application, so a project cannot set it. Remove it or choose another name.";

        return [
            'a name with a space' => [['A B' => 'x'], "'A B' is not a valid environment variable name. A name is a name of letters, digits and underscores, starting with a letter or an underscore."],
            'a name starting with a digit' => [['1A' => 'x'], "'1A' is not a valid environment variable name. A name is a name of letters, digits and underscores, starting with a letter or an underscore."],
            'the image search path' => [['PATH' => '/evil'], $engineSets('PATH')],
            'the published port' => [['PORT' => '8080'], $engineSets('PORT')],
            'the published host' => [['HOSTNAME' => 'x'], $engineSets('HOSTNAME')],
            'the engine prefix' => [['PA_TOKEN' => 'x'], $engineSets('PA_TOKEN')],
            'the engine api token' => [['PANELALPHA_ENGINE_TOKEN' => 'x'], $engineSets('PANELALPHA_ENGINE_TOKEN')],
            'a list instead of a map' => [['A=b'], $notAMap],
            'a string instead of a map' => ['A=b', $notAMap],
        ];
    }

    /**
     * The deploy hands `env_vars` to the Engine only after it has answered, so it
     * refuses the names the env-vars route refuses up front.
     */
    #[DataProvider('refusedEnvVars')]
    public function test_the_deploy_refuses_env_vars_the_engine_refuses(mixed $envVars, string $message): void
    {
        $user = User::factory()->create();
        $this->configureEngine();

        $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            ->postJson('/api/projects/deploy', [
                'service_id' => VirtualService::ID,
                'source_type' => 'git',
                'repo_url' => 'https://github.com/acme/site',
                'env_vars' => $envVars,
            ])
            ->assertStatus(422)
        // CA reads: src/frontend/client-area/src/shared/api/error-message.ts:50 (errors group loop)
            ->assertJsonPath('errors.env_vars', [$message]);

        Http::assertNothingSent();
    }

    public function test_an_empty_value_of_an_engine_name_is_not_refused(): void
    {
        $user = User::factory()->create();
        $this->configureEngine();

        $response = $this->actingAs($user)
        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:501
            ->postJson('/api/projects/deploy', [
                'service_id' => -1,
                'source_type' => 'git',
                'repo_url' => 'https://github.com/acme/site',
                'env_vars' => ['PATH' => '', 'APP_ENV' => 'production'],
            ]);

        // The unknown service is the answer: the env vars passed.
        $response->assertNotFound();
        $this->assertArrayNotHasKey('errors', (array) $response->json());
    }
}

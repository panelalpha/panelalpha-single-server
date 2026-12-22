<?php

namespace Tests\Feature\ClientArea\Hosting;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\OnboardingDomainStep;
use PanelAlpha\ClientArea\Support\ProjectName;
use PanelAlpha\ClientArea\Support\VirtualService;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The files source's project is named after the uploaded archive: the name
 * keeps the file's own letters, a taken one is retried with a suffix, and when
 * no variant is free the step refuses and creates nothing. Without a `name` the
 * Engine would pick an unrelated `app<NNNN>` hostname.
 */
class FilesSourceNameTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        $this->configureEngine();
    }

    public function test_an_accented_file_name_keeps_its_letters_in_the_project_name(): void
    {
        $this->assertSame('uniczip', ProjectName::suggest('üñí-ç.zip'));
        $this->assertSame('strassezip', ProjectName::suggest('Straße.zip'));
        $this->assertSame('readmeabc1234', ProjectName::withSuffix('readmeabc', 1234));
        // The stem is cut so the suffixed name stays within the Engine's 15 characters.
        $this->assertSame('abcdefghijk1234', ProjectName::withSuffix('abcdefghijklmno', 1234));
        $this->assertMatchesRegularExpression('/'.ProjectName::PATTERN.'/', ProjectName::withSuffix('abcdefghijklmno', 9999));

        $finished = $this->engineProject(80, 'uniczip', [
            'domain' => 'uniczip.panelalpha.online',
            'status' => 'active',
            'details' => ['template' => 'dind', 'domain' => 'uniczip.panelalpha.online'],
        ]);
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll (UserCollection)
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Http/Controllers/UserController.php:300 -> projects storeAsync (202 + TaskResource)
            'engine.example.com/api/projects' => Http::response(['data' => [
                'id' => 80,
                'username' => 'uniczip',
                'details' => ['username' => 'uniczip', 'domain' => 'uniczip.panelalpha.online'],
            ]], 202),
            // Engine: core/app/Http/Controllers/TaskController.php:180 -> tasks show (TaskResource)
            'engine.example.com/api/tasks/80' => Http::response(['data' => ['id' => 80, 'status' => 'completed']]),
            // Engine: core/app/Http/Controllers/UserController.php:1310 -> projects show (UserResource)
            'engine.example.com/api/projects/uniczip' => Http::response(['data' => $finished]),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:478
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['source_type' => 'files', 'name' => 'üñí-ç.zip'])
            ->assertStatus(202);

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/projects')
            && ($request->data()['name'] ?? null) === 'uniczip');
    }

    public function test_a_blank_name_is_refused_and_nothing_is_created(): void
    {
        Http::fake();

        foreach (['', '   '] as $name) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:478
            $this->actingAs(User::factory()->create())
                ->postJson('/api/services/'.VirtualService::ID.'/domains', ['source_type' => 'files', 'name' => $name])
                ->assertStatus(422)
                // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:209 (new: a 4xx is not recovered by polling; the wizard shows it)
                ->assertJsonValidationErrors('name');
        }

        Http::assertNothingSent();
        $this->assertSame(0, Application::query()->count());
    }

    public function test_a_file_name_taken_with_every_suffix_is_refused_and_nothing_is_created(): void
    {
        $message = "A project named 'readmemd' already exists. Choose another name.";
        Http::fake([
            // Engine: core/app/Http/Controllers/UserController.php:122 -> projects listAll (UserCollection)
            'engine.example.com/api/projects/all*' => Http::response(['data' => []]),
            // Engine: core/app/Lib/Project/ProvisionChecks.php:40 -> name_taken (422 ProblemException) for every name tried
            'engine.example.com/api/projects' => Http::response([
                'message' => $message,
                'errors' => ['name' => [$message]],
                'problems' => [['field' => 'name', 'code' => 'name_taken', 'message' => $message]],
            ], 422),
        ]);

        // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:478
        $this->actingAs(User::factory()->create())
            ->postJson('/api/services/'.VirtualService::ID.'/domains', ['source_type' => 'files', 'name' => 'readmemd'])
            ->assertStatus(422)
            // CA reads: src/frontend/client-area/src/views/onboarding/files-deploy.ts:209 (new: a 4xx is not recovered by polling; the wizard shows it)
            ->assertJsonPath('errors.domain.0', OnboardingDomainStep::NO_FREE_NAME);

        $names = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/api/projects'))
            ->map(fn ($request) => $request->data()['name'] ?? null)
            ->values()
            ->all();

        // Every attempt names the project after the file; none leaves the name to the Engine.
        $this->assertNotContains(null, $names);
        $this->assertSame('readmemd', $names[0]);
        foreach (array_slice($names, 1) as $name) {
            $this->assertMatchesRegularExpression('/^readmemd\d{4}$/', (string) $name);
        }
        $this->assertSame(0, Application::query()->count());
    }
}

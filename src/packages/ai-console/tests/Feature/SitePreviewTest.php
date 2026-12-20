<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Agents\ConversationTitleAgent;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request as ToolRequest;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Support\ToolGrants;
use PanelAlpha\AiConsole\Tools\PanelTool;
use PanelAlpha\AiConsole\Tools\SitePreview;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\AccessResolver;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\EngineConnection;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The AI Console's `panel_site_preview`: a fresh screenshot of a page of one
 * of the user's projects, taken with the project thumbnail's capture (the
 * Engine's Lighthouse run, `POST lighthouse/generate-report`,
 * core/app/Http/Controllers/LighthouseController.php:57-123), kept with the
 * conversation's files and shown through an `[image:<name>]` marker. The
 * model reads the JSON; a refusal is `{"error": …}`.
 */
final class SitePreviewTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    /** A 1×1 PNG (the test image has no GD to draw one). */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** The image marker of a kept tool image. */
    private const MARKER = '/\[image:(tool-[0-9a-f-]{36}\.(?:png|jpg))\]/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        Storage::fake(ConsoleFiles::DISK);
        Http::preventStrayRequests();
        ConversationTitleAgent::fake(['Site preview']);
    }

    public function test_the_preview_captures_the_users_page_keeps_the_image_and_names_it_after_the_json(): void
    {
        $user = User::factory()->create();
        $this->project('site1');
        $state = app(Conversations::class)->create($user);
        $this->fakeLighthouse();

        $result = (new SitePreview($user, new ToolGrants($state->id)))->handle(new ToolRequest(['project' => 'site1', 'path' => '/menu']));

        // The JSON first, then the marker and the line the Engine tools' images end with.
        [$json] = explode("\n\n", $result, 2);
        $answer = json_decode($json, true);
        $this->assertIsArray($answer);
        $this->assertSame('site1', $answer['project']);
        $this->assertSame('https://site1.example.com/menu', $answer['url']);
        $this->assertSame('https://site1.example.com/menu', $answer['final_url']);
        $this->assertSame(200, $answer['status_code']);
        $this->assertSame('desktop', $answer['viewport']);
        $this->assertSame(['full_page', 1, 1], [$answer['image'], $answer['width'], $answer['height']]);
        $this->assertTrue($answer['shown_to_user']);
        // Vision is on by default: the screenshot is attached for the model in its next step.
        $this->assertSame(SitePreview::SEEN, $answer['note']);
        $this->assertStringEndsWith(Vision::SEEN_LINE, $result);

        // The whole page is kept with the conversation's files.
        $this->assertSame(1, preg_match(self::MARKER, $result, $marker));
        $this->assertStringEndsWith('.png', $marker[1]);
        $this->assertSame(base64_decode(self::PNG), Storage::disk(ConsoleFiles::DISK)->get(ConsoleFiles::directory($state->id).'/'.$marker[1]));

        // The thumbnail's request, on the page the model named; the thumbnail itself is untouched.
        $this->assertSame([['url' => 'https://site1.example.com/menu', 'desktop_preset' => true, 'summary' => false]], $this->lighthouseCalls());
        $this->assertFalse(Storage::disk(ConsoleFiles::DISK)->exists('screenshots/'.Application::query()->firstOrFail()->id.'.jpg'));
    }

    public function test_a_turn_shows_the_screenshot_in_the_call_and_serves_it_to_the_owner(): void
    {
        $user = User::factory()->create();
        $this->project('site1');
        $this->fakePanelMcp([$this->mcpTool('task_get')]);
        $this->fakeLighthouse();
        ConsoleAgent::fake([
            new ToolCall('call_1', 'panel_site_preview', ['project' => 'https://site1.example.com/menu']),
            'Here is your menu page.',
        ]);
        $state = app(Conversations::class)->create($user);

        app(Conversations::class)->send($user, $state, 'Show me the menu page');
        $this->runQueuedTurn();

        // CA: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console thread)
        $detail = $this->actingAs($user)->getJson('/api/ai-console/conversations/'.$state->id)->assertOk();

        // CA reads: src/frontend/client-area/src/views/ai-console/ai-console.api.ts:246 (new: the AI Console tool call and its images)
        $calls = collect((array) $detail->json('data.messages'))->pluck('steps')->flatten(1)->pluck('tool_calls')->flatten(1)->values();
        $call = $calls->firstWhere('tool', 'panel_site_preview');
        $this->assertIsArray($call);
        $this->assertStringContainsString('"status_code":200', (string) $call['result']);
        $this->assertCount(1, $call['images']);
        $this->assertMatchesRegularExpression('#^/api/ai-console/conversations/'.$state->id.'/files/tool-[0-9a-f-]{36}\.png$#', $call['images'][0]);

        // CA: src/frontend/client-area/src/views/ai-console/AiConsoleToolGroup.vue:69 (new: the AI Console image)
        $this->assertSame(base64_decode(self::PNG), $this->actingAs($user)->get($call['images'][0])->assertOk()->streamedContent());
        // CA: src/frontend/client-area/src/views/ai-console/AiConsoleToolGroup.vue:69 (new: the AI Console image)
        $this->actingAs(User::factory()->create())->get($call['images'][0])->assertNotFound();
    }

    public function test_another_users_project_or_another_host_is_refused_before_the_engine_is_asked(): void
    {
        $alice = User::factory()->create();
        $bob = User::factory()->create();
        $this->bindOwners(['alice1' => $alice->id, 'bob1' => $bob->id]);
        $this->fakeLighthouse();
        $tool = new SitePreview($alice);

        foreach (['bob1', 'bob1.example.com', 'https://bob1.example.com/', 'https://example.org/', 'evil.example.net/menu', 'nope'] as $project) {
            $this->assertSame(['error' => PanelTool::NOT_FOUND], $this->answer($tool, ['project' => $project]), $project);
        }

        // A path cannot leave the project's host.
        foreach (['//bob1.example.com/', 'menu', '/a b', '/a\\b'] as $path) {
            $this->assertSame(SitePreview::BAD_PATH, $this->answer($tool, ['project' => 'alice1', 'path' => $path])['error'], $path);
        }
        $this->assertSame([], $this->lighthouseCalls());

        // Her own project, by domain, www. too (taken, but with no conversation to keep it for).
        $own = $this->answer($tool, ['project' => 'www.alice1.example.com']);
        $this->assertSame(['https://alice1.example.com/', SitePreview::NOT_KEPT], [$own['url'], $own['error']]);
    }

    public function test_a_user_without_the_thumbnail_privilege_is_refused(): void
    {
        $user = User::factory()->create();
        $this->project('site1');
        $this->fakeLighthouse();
        $this->app->instance(AccessResolver::class, new class implements AccessResolver
        {
            public function privileges(Authenticatable $user, Application $application): array
            {
                return [];
            }

            public function allows(Authenticatable $user, Application $application, string $privilege): bool
            {
                return false;
            }

            public function allowsUser(Authenticatable $user, string $privilege): bool
            {
                return true;
            }

            public function usersFor(Application $application): \Illuminate\Support\Collection
            {
                return collect();
            }
        });

        $this->assertSame(SitePreview::NO_PRIVILEGE, $this->answer(new SitePreview($user), ['project' => 'site1'])['error']);
        $this->assertSame([], $this->lighthouseCalls());
    }

    public function test_mobile_and_the_first_screen_are_asked_for_and_kept(): void
    {
        $user = User::factory()->create();
        $this->project('site1');
        $state = app(Conversations::class)->create($user);
        $this->fakeLighthouse();

        $result = (new SitePreview($user, new ToolGrants($state->id)))->handle(new ToolRequest(['project' => 'site1', 'viewport' => 'mobile', 'full_page' => false]));

        $this->assertSame([['url' => 'https://site1.example.com/', 'desktop_preset' => false, 'summary' => false]], $this->lighthouseCalls());
        $answer = json_decode(explode("\n\n", $result, 2)[0], true);
        $this->assertIsArray($answer);
        $this->assertSame(['mobile', 'first_screen'], [$answer['viewport'], $answer['image']]);
        $this->assertSame(1, preg_match(self::MARKER, $result, $marker));
        $this->assertStringEndsWith('.jpg', $marker[1]);
    }

    public function test_a_page_without_a_full_page_image_falls_back_to_its_first_screen_and_reports_its_error(): void
    {
        $user = User::factory()->create();
        $this->project('site1');
        $state = app(Conversations::class)->create($user);
        $this->fakeLighthouse($this->report('https://site1.example.com/gone', [
            'fullPageScreenshot' => null,
            'runtimeError' => ['code' => 'ERRORED_DOCUMENT_REQUEST', 'message' => 'Lighthouse was unable to reliably load the page you requested. (Status code: 404)'],
        ], 404));

        $result = (new SitePreview($user, new ToolGrants($state->id)))->handle(new ToolRequest(['project' => 'site1', 'path' => '/gone']));

        $answer = json_decode(explode("\n\n", $result, 2)[0], true);
        $this->assertIsArray($answer);
        $this->assertSame(404, $answer['status_code']);
        $this->assertSame('first_screen', $answer['image']);
        $this->assertStringContainsString('Status code: 404', $answer['page_error']);
        $this->assertSame(1, preg_match(self::MARKER, $result));
    }

    public function test_engine_failures_are_errors_the_model_reads(): void
    {
        $user = User::factory()->create();
        $this->project('site1');
        $tool = new SitePreview($user);

        // Engine: core/app/Http/Controllers/LighthouseController.php:57-123 -> generateReport(): the answers below, in turn
        Http::fake(['engine.example.com/api/lighthouse/generate-report' => Http::sequence()
            // Engine: core/app/Http/Controllers/LighthouseController.php:109 -> generateReport(), 422 a page that redirected off the Engine's domains
            ->push(['message' => 'The page redirected to https://example.org/, which is not a domain hosted on this engine; the report is withheld.'], 422)
            // Engine: core/app/Http/Controllers/LighthouseController.php:60 -> generateReport(), 409 Lighthouse disabled
            ->push(['message' => 'lighthouse service is disabled'], 409)
            // Engine: core/app/Http/Controllers/LighthouseController.php:101 -> generateReport(), 502 LighthouseFailed
            ->push(['message' => 'report file not found'], 502)
            // Engine: core/app/Http/Controllers/LighthouseController.php:122 -> generateReport(), {data: report} with no screenshot
            ->push(['data' => ['requestedUrl' => 'https://site1.example.com/', 'audits' => []]]),
        ]);

        $redirected = $this->answer($tool, ['project' => 'site1']);
        $this->assertStringContainsString('which is not a domain hosted on this engine', $redirected['error']);
        $this->assertSame('https://site1.example.com/', $redirected['url']);
        $this->assertSame(SitePreview::DISABLED, $this->answer($tool, ['project' => 'site1'])['error']);
        $this->assertStringStartsWith('The Engine could not take the screenshot:', $this->answer($tool, ['project' => 'site1'])['error']);
        $this->assertSame(SitePreview::NO_IMAGE, $this->answer($tool, ['project' => 'site1'])['error']);

        // A project without an address yet asks the Engine nothing.
        Application::query()->where('engine_username', 'site1')->update(['domain' => null]);
        $this->assertSame(SitePreview::NO_DOMAIN, $this->answer($tool, ['project' => 'site1'])['error']);
        $this->assertCount(4, $this->lighthouseCalls());
    }

    public function test_the_preview_is_a_panel_tool_that_never_asks_in_destructive_mode(): void
    {
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $grants = new ToolGrants($state->id);

        $this->assertContains('panel_site_preview', array_map(static fn (PanelTool $tool): string => $tool->name(), \PanelAlpha\AiConsole\Tools\PanelTools::for($user, $grants)));

        config(['ai-console.approvals.mode' => 'destructive']);
        $this->assertNull((new SitePreview($user, $grants))->shouldRequestApproval(new ToolRequest(['project' => 'site1'])));
    }

    private function project(string $username): Application
    {
        return Application::query()->create([
            'engine_id' => EngineConnection::DEFAULT_ID,
            'engine_project_id' => 10,
            'engine_username' => $username,
            'name' => $username,
            'domain' => "{$username}.example.com",
            'status' => 'active',
        ]);
    }

    /**
     * A full Lighthouse result (`summary: false`) of a page: its document's
     * status, the first-screen JPEG and the whole-page image.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function report(string $url, array $overrides = [], int $status = 200): array
    {
        return array_replace([
            'requestedUrl' => $url,
            'mainDocumentUrl' => $url,
            'finalDisplayedUrl' => $url,
            'runWarnings' => [],
            'audits' => [
                'final-screenshot' => ['details' => ['type' => 'screenshot', 'timing' => 661, 'data' => 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8\xFF\xE0first-screen")]],
                'network-requests' => ['details' => ['items' => [['url' => $url, 'resourceType' => 'Document', 'statusCode' => $status, 'mimeType' => 'text/html']]]],
            ],
            'fullPageScreenshot' => ['screenshot' => ['data' => 'data:image/png;base64,'.self::PNG, 'width' => 1, 'height' => 1], 'nodes' => []],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>|null  $report  the report every run answers; by default the report of the URL asked for
     */
    private function fakeLighthouse(?array $report = null): void
    {
        Http::fake([
            // Engine: core/app/Http/Controllers/LighthouseController.php:122 -> generateReport(), {data: the Lighthouse result}
            'engine.example.com/api/lighthouse/generate-report' => fn (Request $request) => Http::response([
                'data' => $report ?? $this->report((string) ($request->data()['url'] ?? '')),
            ]),
        ]);
    }

    /**
     * The bodies of the Lighthouse runs the Engine was asked for.
     *
     * @return list<array<string, mixed>>
     */
    private function lighthouseCalls(): array
    {
        return array_values(Http::recorded(static fn (Request $request): bool => str_ends_with($request->url(), '/api/lighthouse/generate-report'))
            ->map(static fn (array $pair): array => $pair[0]->data())
            ->all());
    }

    /**
     * A paid edition's projects: each user sees only their own.
     *
     * @param  array<string, int>  $projects  Engine name => owner id
     */
    private function bindOwners(array $projects): void
    {
        foreach (array_keys($projects) as $username) {
            $this->project($username);
        }

        $this->app->instance(ApplicationRepository::class, new class($projects) implements ApplicationRepository
        {
            /** @param  array<string, int>  $owners */
            public function __construct(private readonly array $owners) {}

            public function forUser(Authenticatable $user, bool $refresh = true): Collection
            {
                return Application::query()->get()->filter(fn (Application $application): bool => ($this->owners[(string) $application->engine_username] ?? null) === $user->getAuthIdentifier())->values();
            }

            public function findForUser(Authenticatable $user, int $id): Application
            {
                return $this->forUser($user)->where('id', $id)->firstOrFail();
            }

            public function domainsInUse(): array
            {
                return [];
            }
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function answer(PanelTool $tool, array $arguments): array
    {
        $answer = json_decode(explode("\n\n", $tool->handle(new ToolRequest($arguments)), 2)[0], true);
        $this->assertIsArray($answer);

        return $answer;
    }

    /** Run the newest queued `BroadcastAgent` the way the worker does, after a trip through serialisation. */
    private function runQueuedTurn(): void
    {
        $job = Queue::pushed(ConsoleTurnJob::class)->last();
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);
        $job = unserialize(serialize($job));
        $this->assertInstanceOf(ConsoleTurnJob::class, $job);

        try {
            $job->handle();
        } catch (\Throwable $e) {
            $job->failed($e);
        }
    }
}

<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Files\StoredImage;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Tools\SitePreview;
use PanelAlpha\AiConsole\Vision\ShowToolImages;
use PanelAlpha\AiConsole\Vision\Vision;
use PanelAlpha\ClientArea\Contracts\PanelSettings;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\EngineConnection;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * The model sees the images its tools answer with (`Vision\ShowToolImages`):
 * laravel/ai sends a tool result to the provider as text, so the step after
 * the calls is sent one user message with the conversation's own images
 * attached. It exists only in that step's request (laravel/ai's
 * `StartingStep` sees the step as sent); nothing is stored.
 */
final class VisionTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    /** A 1×1 PNG (the test image has no GD to draw one). */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var list<list<Message>> the messages of each console step as sent */
    private array $sent = [];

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
        Event::listen(StartingStep::class, function (StartingStep $step): void {
            if ($step->agent instanceof ConsoleAgent) {
                $this->sent[] = array_values($step->messages);
            }
        });
    }

    public function test_the_step_after_a_preview_is_sent_the_screenshot_and_nothing_of_it_is_stored(): void
    {
        $user = User::factory()->create();
        $state = $this->previewTurn($user, 'The page looks right.');

        $this->assertCount(2, $this->sent);
        // The first step is the user's message, as it was.
        $this->assertSame('Check my site', $this->last(0)->content);

        // The step after the call: the tool result, then the images for the model.
        [$results, $images] = array_slice($this->sent[1], -2);
        $this->assertInstanceOf(ToolResultMessage::class, $results);
        $this->assertStringContainsString(SitePreview::SEEN, $results->toolResults->first()->text());
        $this->assertStringContainsString(Vision::SEEN_LINE, $results->toolResults->first()->text());
        $this->assertInstanceOf(UserMessage::class, $images);
        $this->assertSame(ShowToolImages::TEXT, $images->content);
        $this->assertSame([ConsoleFiles::DISK], $this->attached($images)->pluck('disk')->unique()->all());
        $this->assertCount(1, $this->attached($images));
        $this->assertStringStartsWith(ConsoleFiles::directory($state->id).'/tool-', (string) $this->attached($images)->first()?->path);

        // Only the step's request carried it: the stored turn is the user's message and the answer.
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->refresh()->status);
        $rows = DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->get();
        $this->assertSame(['user', 'assistant'], $rows->pluck('role')->all());
        $this->assertStringNotContainsString(ShowToolImages::TEXT, (string) json_encode($rows));
        $this->assertSame('[]', (string) $rows->firstWhere('role', 'user')?->attachments);
    }

    public function test_nothing_is_attached_when_vision_is_off_and_the_tool_says_so(): void
    {
        app(PanelSettings::class)->set(Vision::SETTING, 'false');
        $user = User::factory()->create();

        $this->previewTurn($user, 'Look at the screenshot above: does it look right?');

        $this->assertCount(2, $this->sent);
        $last = $this->last(1);
        $this->assertInstanceOf(ToolResultMessage::class, $last);
        $this->assertStringContainsString(SitePreview::SHOWN, $last->toolResults->first()->text());
        $this->assertStringContainsString(Vision::SHOWN_LINE, $last->toolResults->first()->text());

        // The setting wins over the config; the config alone turns it off too.
        app(PanelSettings::class)->forget(Vision::SETTING);
        $this->assertTrue(app(Vision::class)->seesImages());
        config(['ai-console.vision' => false]);
        $this->assertFalse(app(Vision::class)->seesImages());
        app(PanelSettings::class)->set(Vision::SETTING, 'true');
        $this->assertTrue(app(Vision::class)->seesImages());
    }

    public function test_an_engine_tools_images_are_attached_only_from_this_conversation_and_at_most_three(): void
    {
        $user = User::factory()->create();
        $files = app(ConsoleFiles::class);
        $state = app(Conversations::class)->create($user);
        $other = app(Conversations::class)->create(User::factory()->create());
        $foreign = (string) $files->storeToolImage($other->id, self::PNG, 'image/png');
        $own = [];
        for ($i = 0; $i < 4; $i++) {
            $own[] = (string) $files->storeToolImage($state->id, self::PNG, 'image/png');
        }

        // The Engine tool's text names another conversation's file, a path and four of this conversation's images.
        $text = "Took the screenshots.\n".implode("\n", array_map(
            static fn (string $name): string => sprintf(ConsoleFiles::MARKER, $name),
            [$foreign, '../../.env', ...$own],
        ));
        $this->fakePanelMcp([$this->mcpTool('screenshot_take')], results: ['screenshot_take' => $text]);
        ConsoleAgent::fake([new ToolCall('call_1', 'mcp_tools_screenshot_take', ['name' => 'site1']), 'Done.']);

        app(Conversations::class)->send($user, $state, 'Take screenshots');
        $this->runQueuedTurn();

        $images = $this->last(1);
        $this->assertInstanceOf(UserMessage::class, $images);
        $this->assertSame(
            array_map(static fn (string $name): string => ConsoleFiles::directory($state->id).'/'.$name, array_slice($own, 0, Vision::MAX_IMAGES)),
            $this->attached($images)->pluck('path')->all(),
        );
    }

    public function test_drivers_without_images_and_models_that_refused_them_are_sent_none(): void
    {
        $vision = app(Vision::class);
        $this->assertTrue($vision->seesImages());
        foreach (Vision::BLIND_DRIVERS as $driver) {
            config(['ai-console.provider.driver' => $driver]);
            $this->assertFalse($vision->seesImages(), $driver);
        }
        config(['ai-console.provider.driver' => 'openai-compatible']);

        // A model that fails the step with the screenshot: that turn fails, the retry goes through without it.
        $user = User::factory()->create();
        $refuse = static function (string $prompt, Collection $attachments): string {
            if ($attachments->isNotEmpty()) {
                throw new \RuntimeException('This model does not support image input.');
            }

            return 'Here is your site.';
        };
        $state = $this->previewTurn($user, $refuse);
        $this->assertSame(ConsoleConversation::STATUS_FAILED, $state->refresh()->status);
        $this->assertFalse($vision->seesImages());
        $this->assertTrue($vision->seesImages('another-model'));

        $this->sent = [];
        $this->previewTurn($user, $refuse, $state);
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->refresh()->status);
        $this->assertInstanceOf(ToolResultMessage::class, $this->last(1));
        $this->assertStringContainsString(SitePreview::SHOWN, $this->last(1)->toolResults->first()->text());
    }

    public function test_a_rate_limit_on_an_image_step_keeps_the_images(): void
    {
        $user = User::factory()->create();
        $state = $this->previewTurn($user, static function (string $prompt, Collection $attachments): string {
            throw RateLimitedException::forProvider('ai-console', 429);
        });

        $this->assertSame(ConsoleConversation::STATUS_FAILED, $state->refresh()->status);
        $this->assertTrue(app(Vision::class)->seesImages());
    }

    /**
     * One turn in which the model calls `panel_site_preview` on the user's
     * project, then answers.
     *
     * @param  string|\Closure  $answer  the model's answer after the call
     */
    private function previewTurn(User $user, string|\Closure $answer, ?ConsoleConversation $state = null): ConsoleConversation
    {
        if (! Application::query()->where('engine_username', 'site1')->exists()) {
            Application::query()->create([
                'engine_id' => EngineConnection::DEFAULT_ID,
                'engine_project_id' => 10,
                'engine_username' => 'site1',
                'name' => 'site1',
                'domain' => 'site1.example.com',
                'status' => 'active',
            ]);
        }
        $this->fakePanelMcp([$this->mcpTool('task_get')]);
        $png = 'data:image/png;base64,'.self::PNG;
        Http::fake([
            // Engine: core/app/Http/Controllers/LighthouseController.php:122 -> generateReport(), {data: the Lighthouse result}
            'engine.example.com/api/lighthouse/generate-report' => static fn (Request $request) => Http::response(['data' => [
                'requestedUrl' => $request->data()['url'] ?? null,
                'mainDocumentUrl' => $request->data()['url'] ?? null,
                'finalDisplayedUrl' => $request->data()['url'] ?? null,
                'audits' => ['final-screenshot' => ['details' => ['type' => 'screenshot', 'data' => $png]]],
                'fullPageScreenshot' => ['screenshot' => ['data' => $png, 'width' => 1, 'height' => 1], 'nodes' => []],
            ]]),
        ]);
        ConsoleAgent::fake([new ToolCall('call_1', 'panel_site_preview', ['project' => 'site1']), $answer]);

        $state ??= app(Conversations::class)->create($user);
        app(Conversations::class)->send($user, $state, 'Check my site');
        $this->runQueuedTurn();

        return $state;
    }

    /** The last message of a step as sent. */
    private function last(int $step): Message
    {
        $messages = $this->sent[$step] ?? [];
        $this->assertNotSame([], $messages);

        return $messages[count($messages) - 1];
    }

    /**
     * @return Collection<int, StoredImage>
     */
    private function attached(Message $message): Collection
    {
        $this->assertInstanceOf(UserMessage::class, $message);

        return $message->attachments->filter(static fn (mixed $file): bool => $file instanceof StoredImage)->values();
    }

    /** Run the newest queued `BroadcastAgent` the way the worker does, `failed()` on an exception. */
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

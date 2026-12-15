<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\Step;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use PanelAlpha\AiConsole\Agents\CompactionAgent;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Compaction\CompactContext;
use PanelAlpha\AiConsole\Compaction\Compaction;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use Tests\TestCase;

/**
 * Compaction inside a long turn (laravel/ai#669, step middleware): once the
 * provider reports a full context for a step, the model summarises the older
 * history and steps, and every later step of the run is sent the user message,
 * the newest steps and the summary.
 */
final class CompactContextTest extends TestCase
{
    use AiConsoleFixtures, RefreshDatabase;

    public function test_a_full_context_between_steps_is_compacted_and_stays_compacted(): void
    {
        $this->configureConsole();
        CompactionAgent::fake(['Summary of the earlier work.']);
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $notified = [];
        $agent = new ConsoleAgent($state);
        $middleware = new CompactContext($agent, app(ConversationCompactor::class), function (string $type) use (&$notified): void {
            $notified[] = $type;
        });

        $messages = [
            new UserMessage('an older question'),
            new AssistantMessage('an older answer'),
            new UserMessage('fix the shop'),
            ...$this->exchange('a', 'project_list'),
            ...$this->exchange('b', 'container_service_logs'),
            ...$this->exchange('c', 'deploy_log_get'),
        ];
        $full = ConversationCompactor::limit();

        $sent = $this->sendStep($middleware, $messages, $full);

        $this->assertSame(['compaction_started', 'compaction_finished'], $notified);
        $this->assertSame('fix the shop', $sent->messages[0]->content);
        $this->assertCount(5, $sent->messages);
        $this->assertStringContainsString('Summary of the earlier work.', (string) $sent->instructions);
        CompactionAgent::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'an older question')
            && str_contains($prompt->prompt, '[tool call: project_list')
            && ! str_contains($prompt->prompt, 'deploy_log_get'));
        $this->assertSame('Summary of the earlier work.', $state->refresh()->summary);
        $this->assertSame([Compaction::TRIGGER_IN_RUN], array_map(static fn (Compaction $entry): string => $entry->trigger, $state->compactionHistory()));

        // The next step of the same run, with room again, keeps the cut.
        $later = $this->sendStep($middleware, [...$messages, ...$this->exchange('d', 'app_health_check')], 1000);

        $this->assertCount(2, $notified);
        $this->assertSame('fix the shop', $later->messages[0]->content);
        $this->assertCount(7, $later->messages);
    }

    public function test_the_history_keeps_the_newest_compactions_and_counts_on(): void
    {
        $this->configureConsole();
        CompactionAgent::fake(['The newest summary.']);
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $old = array_map(static fn (int $id): array => (new Compaction($id, Compaction::TRIGGER_AUTO, null, 1000, 2, 'Summary '.$id, null))->toArray(), range(1, Compaction::KEPT));
        $state->forceFill(['compactions' => Compaction::KEPT, 'compaction_history' => $old])->save();

        app(ConversationCompactor::class)->compactInRun($state, 'Summary '.Compaction::KEPT, [new UserMessage('fix the shop')]);

        $history = $state->refresh()->compactionHistory();
        $this->assertSame(Compaction::KEPT + 1, $state->compactions);
        $this->assertSame(range(2, Compaction::KEPT + 1), array_map(static fn (Compaction $entry): int => $entry->id, $history));
        $this->assertSame('The newest summary.', $history[Compaction::KEPT - 1]->summary);
        $this->assertSame(Compaction::TRIGGER_IN_RUN, $history[Compaction::KEPT - 1]->trigger);
    }

    public function test_a_step_with_room_is_sent_as_it_is(): void
    {
        $this->configureConsole();
        CompactionAgent::fake(['never']);
        $user = User::factory()->create();
        $state = app(Conversations::class)->create($user);
        $agent = new ConsoleAgent($state);
        $middleware = new CompactContext($agent, app(ConversationCompactor::class), static function (): void {});
        $messages = [new UserMessage('hi'), ...$this->exchange('a', 'project_list')];

        $sent = $this->sendStep($middleware, $messages, 500);

        $this->assertCount(3, $sent->messages);
        CompactionAgent::assertNeverPrompted();
    }

    /**
     * @param  list<\Laravel\Ai\Messages\Message>  $messages
     */
    private function sendStep(CompactContext $middleware, array $messages, int $lastStepTokens): PendingStep
    {
        $step = new PendingStep(
            number: 1,
            isFinalStep: false,
            provider: ConsoleProvider::NAME,
            model: 'test-model',
            instructions: 'base',
            messages: $messages,
            tools: [],
            schema: null,
            options: null,
            steps: [new Step('', [], [], FinishReason::ToolCalls, new TextUsage($lastStepTokens - 100, 100), new Meta, '', [])],
        );

        $sent = null;
        $middleware->handle($step, function (PendingStep $step) use (&$sent): string {
            $sent = $step;

            return 'next';
        });
        $this->assertInstanceOf(PendingStep::class, $sent);

        return $sent;
    }

    /**
     * @return list<\Laravel\Ai\Messages\Message>
     */
    private function exchange(string $id, string $tool): array
    {
        return [
            new AssistantMessage('', new Collection([new ToolCall($id, $tool, [])])),
            new ToolResultMessage(new Collection([new ToolResult($id, $tool, [], 'ok')])),
        ];
    }
}

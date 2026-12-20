<?php

namespace Tests\AiConsole\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Agents\ConversationTitleAgent;
use Laravel\Ai\Contracts\Approvable;
use PanelAlpha\AiConsole\Runs\ConsoleTurnJob;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Conversations;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Tools\AskUser;
use PanelAlpha\ClientArea\Support\Payload;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * `ask_user`: the agent shows the user clickable choices. The questions are
 * checked (a bad one goes back to the model to fix), the call never waits for
 * an approval, and the turn ends after the step that asked: the model cannot
 * go on and answer its own question.
 */
final class AskUserTest extends TestCase
{
    use AiConsoleFixtures, EngineFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureEngine();
        $this->configureConsole();
        $this->spyBroadcasts();
        Queue::fake();
        ConversationTitleAgent::fake(['Domain']);
    }

    public function test_the_questions_are_checked_before_they_are_shown(): void
    {
        $tool = new AskUser;

        $this->assertSame(AskUser::SHOWN, $tool->handle(new Request(['questions' => [$this->question()]])));
        $this->assertSame(AskUser::SHOWN, $tool->handle(new Request(['questions' => [
            $this->question(),
            ['question' => 'Which extras?', 'multi_select' => true, 'allow_other' => false, 'options' => [
                ['label' => 'Backups', 'value' => 'Turn on daily backups', 'description' => 'Kept for 7 days'],
                ['label' => 'Staging'],
            ]],
        ]])));

        $refusals = [
            'no questions' => [],
            'six questions' => array_fill(0, 6, $this->question()),
            'one option' => [['question' => 'Sure?', 'options' => [['label' => 'Yes']]]],
            'nine options' => [['question' => 'Which?', 'options' => array_fill(0, 9, ['label' => 'A'])]],
            'a long label' => [['question' => 'Which?', 'options' => [['label' => str_repeat('x', 61)], ['label' => 'B']]]],
            'no question text' => [['options' => [['label' => 'A'], ['label' => 'B']]]],
            'a label missing' => [['question' => 'Which?', 'options' => [['value' => 'a'], ['label' => 'B']]]],
        ];
        foreach ($refusals as $case => $questions) {
            $answer = Payload::object(json_decode($tool->handle(new Request(['questions' => $questions])), true));
            $this->assertStringStartsWith('The questions were not shown: ', Payload::string($answer['error'] ?? null), $case);
            $this->assertNotSame([], Payload::object($answer['errors'] ?? null), $case);
        }

        $this->assertNotInstanceOf(Approvable::class, $tool);
    }

    public function test_the_turn_ends_after_the_questions_are_shown_even_when_every_call_asks(): void
    {
        config(['ai-console.approvals.mode' => 'always']);
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        // The second answer would be the model going on past its own question: it is never asked for.
        ConsoleAgent::fake([
            new ToolCall('call_ask', AskUser::NAME, ['questions' => [$this->question()]]),
            'I will pick the free subdomain for you.',
        ]);
        $state = app(Conversations::class)->create($user);

        app(Conversations::class)->send($user, $state, 'Put my shop online');
        $this->runQueuedTurn();

        $state->refresh();
        $this->assertSame(ConsoleConversation::STATUS_IDLE, $state->status);
        $this->assertSame('completed', $this->consoleEvents($state->id, 'turn_finished')[0]['status'] ?? null);
        $row = DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->where('role', 'assistant')->first();
        $this->assertNotNull($row);
        $steps = Payload::objects(json_decode(Payload::string($row->steps), true));
        $this->assertCount(1, $steps);
        $call = Payload::objects($steps[0]['tool_calls'] ?? null)[0] ?? [];
        $this->assertSame(AskUser::NAME, $call['name'] ?? null);
        $this->assertSame(AskUser::SHOWN, $call['result'] ?? null);
        $this->assertStringNotContainsString('free subdomain', Payload::string($row->content));

        ConsoleAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            $names = array_map(static fn ($tool): string => method_exists($tool, 'name') ? $tool->name() : '', [...$prompt->agent->tools()]);

            return in_array(AskUser::NAME, $names, true) && str_contains((string) $prompt->agent->instructions(), 'call `ask_user`');
        });
    }

    public function test_refused_questions_go_back_to_the_model_and_the_turn_goes_on(): void
    {
        $user = User::factory()->create();
        $this->fakePanelMcp([$this->mcpTool('project_list')]);
        ConsoleAgent::fake([
            new ToolCall('call_ask', AskUser::NAME, ['questions' => [['question' => 'Sure?', 'options' => [['label' => 'Yes']]]]]),
            'Shall I go on?',
        ]);
        $state = app(Conversations::class)->create($user);

        app(Conversations::class)->send($user, $state, 'Put my shop online');
        $this->runQueuedTurn();

        $this->assertSame('Shall I go on?', DB::table('agent_conversation_messages')->where('conversation_id', $state->id)->where('role', 'assistant')->value('content'));
    }

    /**
     * @return array<string, mixed>
     */
    private function question(): array
    {
        return ['question' => 'Which domain should the shop use?', 'options' => [
            ['label' => 'shop.example.com'],
            ['label' => 'A free subdomain', 'value' => 'Use a free subdomain'],
        ]];
    }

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

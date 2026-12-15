<?php

namespace Tests\AiConsole\Unit;

use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use PanelAlpha\AiConsole\Compaction\HistoryCut;
use PanelAlpha\AiConsole\Compaction\Summarizer;
use PanelAlpha\AiConsole\Compaction\Transcript;
use PanelAlpha\AiConsole\Mcp\ConsoleMcpTool;
use Tests\TestCase;

/**
 * The AI Console's compaction cut points (laravel/ai#669): a cut never parts a
 * tool result from the assistant message that made its call, and the kept
 * history starts with the user message.
 */
final class HistoryCutTest extends TestCase
{
    public function test_a_running_turn_keeps_its_user_message_and_newest_steps(): void
    {
        $messages = [
            new UserMessage('old question'),
            new AssistantMessage('old answer'),
            new UserMessage('fix my site'),
            ...$this->step('a', 'project_list'),
            ...$this->step('b', 'container_service_logs'),
            ...$this->step('c', 'deploy_log_get'),
        ];

        $cut = HistoryCut::inRun($messages, keepSteps: 2);

        $this->assertNotNull($cut);
        $this->assertSame(2, $cut->userIndex);
        // Removed: the old turn and the first step (its call and its result).
        $this->assertCount(4, $cut->removed);
        $this->assertSame('fix my site', $cut->kept[0]->content);
        $this->assertInstanceOf(AssistantMessage::class, $cut->kept[1]);
        $this->assertSame('container_service_logs', $cut->kept[1]->toolCalls->first()?->name);
        $this->assertInstanceOf(ToolResultMessage::class, $cut->kept[count($cut->kept) - 1]);
    }

    public function test_a_short_turn_keeps_all_its_steps_and_cuts_only_the_history(): void
    {
        $messages = [
            new UserMessage('old question'),
            new AssistantMessage('old answer'),
            new UserMessage('list my projects'),
            ...$this->step('a', 'project_list'),
        ];

        $cut = HistoryCut::inRun($messages, keepSteps: 2);

        $this->assertNotNull($cut);
        $this->assertCount(2, $cut->removed);
        $this->assertCount(3, $cut->kept);
    }

    public function test_nothing_is_cut_from_a_first_short_turn(): void
    {
        $this->assertNull(HistoryCut::inRun([new UserMessage('hi'), ...$this->step('a', 'project_list')], keepSteps: 2));
        $this->assertNull(HistoryCut::inRun([new AssistantMessage('no user message')], keepSteps: 2));
    }

    public function test_a_planned_cut_holds_on_a_history_that_grew(): void
    {
        $messages = [new UserMessage('old'), new AssistantMessage('answer'), new UserMessage('now'), ...$this->step('a', 'x')];
        $cut = HistoryCut::inRun($messages, keepSteps: 1);
        $this->assertNotNull($cut);

        $grown = [...$messages, ...$this->step('b', 'y')];
        $again = HistoryCut::at($grown, $cut->userIndex, $cut->from);

        $this->assertNotNull($again);
        $this->assertSame($cut->removed, $again->removed);
        $this->assertCount(count($cut->kept) + 2, $again->kept);
    }

    public function test_stored_turns_keep_the_newest_turns(): void
    {
        $roles = ['user', 'assistant', 'user', 'assistant', 'user', 'assistant'];

        $this->assertSame(2, HistoryCut::storedTurns($roles, 2));
        $this->assertSame(4, HistoryCut::storedTurns($roles, 1));
        $this->assertNull(HistoryCut::storedTurns($roles, 3));
        $this->assertNull(HistoryCut::storedTurns([], 1));
    }

    public function test_the_transcript_names_tools_and_cuts_long_results(): void
    {
        $text = (new Transcript(toolResultChars: 20))->render([
            new UserMessage('why is shop down?'),
            ...$this->step('a', 'container_service_logs', str_repeat('x', 100)),
        ]);

        $this->assertStringContainsString('USER: why is shop down?', $text);
        $this->assertStringContainsString('[tool call: container_service_logs', $text);
        $this->assertStringContainsString('[tool result: container_service_logs]', $text);
        $this->assertStringContainsString('[cut]', $text);
        $this->assertStringNotContainsString(str_repeat('x', 100), $text);
    }

    public function test_an_oversized_transcript_keeps_its_start_and_end(): void
    {
        $fitted = Summarizer::fit('START'.str_repeat('m', 1000).'END', 100);

        $this->assertStringStartsWith('START', $fitted);
        $this->assertStringEndsWith('END', $fitted);
        $this->assertStringContainsString('cut to fit', $fitted);
    }

    public function test_destructive_tool_names_match_whole_words_only(): void
    {
        $this->assertTrue(ConsoleMcpTool::matchesDestructivePattern('project_delete'));
        $this->assertTrue(ConsoleMcpTool::matchesDestructivePattern('backup_restore'));
        $this->assertTrue(ConsoleMcpTool::matchesDestructivePattern('git_change_branch'));
        $this->assertFalse(ConsoleMcpTool::matchesDestructivePattern('project_list'));
        $this->assertFalse(ConsoleMcpTool::matchesDestructivePattern('restorepoint_list_get'));
    }

    /**
     * @return list<Message>
     */
    private function step(string $id, string $tool, string $result = 'ok'): array
    {
        return [
            new AssistantMessage('', new Collection([new ToolCall($id, $tool, [])])),
            new ToolResultMessage(new Collection([new ToolResult($id, $tool, [], $result)])),
        ];
    }
}

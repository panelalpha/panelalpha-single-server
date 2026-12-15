<?php

namespace Tests\AiConsole\Unit;

use Laravel\Ai\Tools\Request;
use PanelAlpha\AiConsole\Mcp\TaskWaitTool;
use Tests\TestCase;

/**
 * `task_wait`: one tool call follows an Engine task to its end, so a deploy
 * costs the agent one step instead of a step per `task_get`.
 */
final class TaskWaitToolTest extends TestCase
{
    public function test_it_waits_until_the_task_ends_and_answers_its_final_state(): void
    {
        $states = ['queued', 'running', 'completed'];
        $asked = [];
        $slept = 0;
        $tool = new TaskWaitTool(
            function (array $arguments) use (&$states, &$asked): string {
                $asked[] = $arguments;
                // Engine: core/app/Mcp/Tools/Api/ApiTool.php (an API tool answers {status, data: <the controller's JSON>})
                return (string) json_encode(['status' => 200, 'data' => ['data' => ['id' => 7, 'status' => array_shift($states)]]]);
            },
            function (int $seconds) use (&$slept): void {
                $slept += $seconds;
            },
        );

        $answer = $tool->handle(new Request(['id' => 7]));

        $this->assertSame('completed', TaskWaitTool::statusIn($answer));
        $this->assertSame([['id' => 7], ['id' => 7], ['id' => 7]], $asked);
        $this->assertSame(6, $slept);
    }

    public function test_it_gives_up_after_the_seconds_it_was_given(): void
    {
        $tool = new TaskWaitTool(
            // Engine: core/app/Mcp/Tools/Api/ApiTool.php (an API tool answers {status, data: <the controller's JSON>})
            fn (array $arguments): string => (string) json_encode(['status' => 200, 'data' => ['data' => ['id' => 7, 'status' => 'running']]]),
            function (int $seconds): void {},
        );

        $answer = json_decode($tool->handle(new Request(['id' => 7, 'seconds' => 7])), true);

        $this->assertIsArray($answer);
        $this->assertTrue($answer['still_running']);
        $this->assertSame('running', $answer['status']);
    }

    public function test_a_missing_id_is_refused(): void
    {
        $tool = new TaskWaitTool(fn (array $arguments): string => '{}', function (int $seconds): void {});

        $this->assertStringContainsString('task id', $tool->handle(new Request([])));
    }
}

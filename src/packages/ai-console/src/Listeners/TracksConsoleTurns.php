<?php

namespace PanelAlpha\AiConsole\Listeners;

use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StreamingAgent;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Broadcasting\ConsoleEvents;
use PanelAlpha\AiConsole\Models\ConsoleConversation;

/**
 * Follows a console turn through laravel/ai's own events:
 *
 *  - `StreamingAgent` – the queued run started in the worker: the
 *    conversation is running (`ai_console.turn_started`);
 *  - `StepCompleted` – the provider answered a step: its input plus output
 *    tokens are the context the next request starts from, which compaction
 *    measures (`context_tokens`), and they add to the conversation's totals.
 */
final class TracksConsoleTurns
{
    public function __construct(private readonly ConsoleEvents $events) {}

    public function started(StreamingAgent $event): void
    {
        $agent = $event->prompt->agent;
        if (! $agent instanceof ConsoleAgent || ! $agent->isCurrentTurn()) {
            return;
        }

        $state = $agent->state;
        $state->forceFill(['status' => ConsoleConversation::STATUS_RUNNING, 'running_since' => now(), 'last_error' => null, 'last_error_code' => null])->save();
        $this->events->send($state, 'turn_started');
    }

    public function stepCompleted(StepCompleted $event): void
    {
        $agent = $event->agent;
        if (! $agent instanceof ConsoleAgent || ! $agent->isCurrentTurn()) {
            return;
        }

        $usage = $event->response->usage;
        $state = $agent->state;
        $state->forceFill([
            'context_tokens' => $usage->inputTokens + $usage->outputTokens,
            'input_tokens' => $state->input_tokens + $usage->inputTokens,
            'output_tokens' => $state->output_tokens + $usage->outputTokens,
        ])->save();
    }
}

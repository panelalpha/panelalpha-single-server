<?php

namespace PanelAlpha\AiConsole\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use PanelAlpha\AiConsole\Broadcasting\ConsoleEvents;
use PanelAlpha\AiConsole\Compaction\Compaction;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use Throwable;

/**
 * The user's `/compact`: summarise every stored turn but the newest, now.
 * It runs no agent turn (only the summariser's one model call), so it is a
 * plain job rather than laravel/ai's `BroadcastAgent`.
 */
final class CompactConsoleConversation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly string $conversationId,
        public readonly int $userId,
        public readonly string $invocationId,
    ) {
        $connection = config('ai-console.queue.connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
        $queue = config('ai-console.queue.name');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    public function handle(ConversationCompactor $compactor, ConsoleEvents $events, ConsoleProvider $provider): void
    {
        $state = ConsoleConversation::query()->find($this->conversationId);
        if ($state === null || $state->user_id !== $this->userId || $state->invocation_id !== $this->invocationId) {
            return;
        }

        $provider->apply();
        $notify = fn (string $type, array $data = []) => $events->send($state, $type, ['invocation_id' => $this->invocationId, ...$data]);

        $state->forceFill(['status' => ConsoleConversation::STATUS_COMPACTING, 'running_since' => now()])->save();
        $notify('compaction_started', ['trigger' => Compaction::TRIGGER_MANUAL, 'context_tokens' => $state->context_tokens]);

        $error = null;
        $code = null;
        try {
            $compaction = $compactor->compactStored($state, Compaction::TRIGGER_MANUAL, keepTurns: 1);
            $notify('compaction_finished', [
                'trigger' => Compaction::TRIGGER_MANUAL,
                'messages_compacted' => $compaction === null ? 0 : $compaction->messagesCompacted,
                'through_message_id' => $compaction === null ? null : $compaction->throughMessageId,
            ]);
        } catch (Throwable $e) {
            report($e);
            $error = ConsoleTurns::errorMessage($e);
            $code = ConsoleTurns::errorCode($e);
            $notify('compaction_failed', ['trigger' => Compaction::TRIGGER_MANUAL, 'error' => $error]);
        }

        $state->forceFill(['status' => ConsoleConversation::STATUS_IDLE, 'invocation_id' => null, 'running_since' => null, 'last_error' => $error, 'last_error_code' => $code])->save();
        $notify('turn_finished', [
            'status' => $error === null ? 'completed' : 'failed',
            'error' => $error,
            'error_code' => $code,
            'upgrade' => ConsoleTurns::upgradeOffered($code),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        ConsoleConversation::query()
            ->where('id', $this->conversationId)
            ->where('invocation_id', $this->invocationId)
            ->update(['status' => ConsoleConversation::STATUS_IDLE, 'invocation_id' => null, 'running_since' => null]);
    }
}

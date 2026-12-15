<?php

namespace PanelAlpha\AiConsole\Broadcasting;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use Throwable;

/**
 * Where a console conversation's events go: the owner's private channel
 * (`user.{gravatar_hash}`, the one the Client Area already listens on).
 *
 * laravel/ai broadcasts the stream itself (`BroadcastAgent`: every stream
 * event under its own type, `.text_delta`, `.tool_call`, …, carrying the
 * turn's `invocation_id`). The console adds its own turn events the same way,
 * named `ai_console.<type>` and carrying the conversation id too:
 * `turn_queued`, `turn_started`, `turn_finished`, `compaction_started`,
 * `compaction_finished`, `compaction_failed`, `conversation_updated`.
 */
final class ConsoleEvents
{
    public const PREFIX = 'ai_console.';

    public static function channel(PanelUser $user): PrivateChannel
    {
        return new PrivateChannel($user->receivesBroadcastNotificationsOn());
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function send(ConsoleConversation $state, string $type, array $data = []): void
    {
        $user = ConsoleTurns::user($state->user_id);
        if ($user === null) {
            return;
        }

        try {
            Broadcast::on(self::channel($user))
                ->as(self::PREFIX.$type)
                ->with(['invocation_id' => $state->invocation_id, ...$data, 'type' => $type, 'conversation_id' => $state->id])
                ->sendNow();
        } catch (Throwable $e) {
            // A lost push must not fail the turn: the console reloads the conversation when it ends.
            report($e);
        }
    }
}

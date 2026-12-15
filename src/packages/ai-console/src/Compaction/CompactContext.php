<?php

namespace PanelAlpha\AiConsole\Compaction;

use Closure;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Responses\Data\Step;
use PanelAlpha\AiConsole\Agents\ConsoleAgent;
use PanelAlpha\AiConsole\Support\Settings;
use Throwable;

/**
 * Step middleware that compacts the conversation (the pattern the laravel/ai
 * maintainers give in laravel/ai#669: rewrite the step's messages with
 * `PendingStep::withMessages()`). The trigger is the context size the
 * provider reported, measured against `ConversationCompactor::limit()`:
 *
 *  - **first step of a new turn**: the size of the previous turn's last
 *    answer (`context_tokens`). The stored turns before the newest
 *    `keep_turns` are summarised and the boundary moves past them; this step
 *    is sent without them.
 *  - **later steps of a long turn**: the size of the previous step. The
 *    history and the turn's older steps are summarised; from then on every
 *    step of this run is sent the turn's user message plus the newest
 *    `keep_steps` steps. A run only appends to its history, so a cut planned
 *    once still holds for the later steps, and moves forward when the context
 *    fills up again.
 *
 * The summary goes in the instructions. A failed summary never fails the
 * turn: the step goes out uncompacted.
 */
final class CompactContext
{
    /** Messages at the start of the run's history the summary already covers. */
    private int $dropped = 0;

    private ?int $userIndex = null;

    private ?int $from = null;

    private ?string $summary = null;

    /**
     * @param  Closure(string, array<string, mixed>): void  $notify  `compaction_started` / `compaction_finished` / `compaction_failed`
     */
    public function __construct(
        private readonly ConsoleAgent $agent,
        private readonly ConversationCompactor $compactor,
        private readonly Closure $notify,
    ) {}

    public function handle(PendingStep $step, Closure $next): mixed
    {
        $messages = array_values($step->messages);

        if ($step->isFirstStep()) {
            $this->beforeTurn($messages);
        } else {
            $tokens = self::contextTokens($step);
            if ($tokens !== null && ConversationCompactor::due($tokens)) {
                $this->inRun($messages, $tokens);
            }
        }

        $kept = null;
        if ($this->userIndex !== null && $this->from !== null) {
            $kept = HistoryCut::at($messages, $this->userIndex, $this->from)?->kept;
        } elseif ($this->dropped > 0) {
            $kept = array_slice($messages, $this->dropped);
        }

        if ($kept !== null) {
            $step = $step->withMessages($kept)->withInstructions($this->agent->instructionsWith($this->summary));
        }

        return $next($step);
    }

    /** The provider-reported context size of the newest completed step, if any. */
    public static function contextTokens(PendingStep $step): ?int
    {
        $last = $step->steps === [] ? null : $step->steps[array_key_last($step->steps)];
        if (! $last instanceof Step) {
            return null;
        }

        return $last->usage->inputTokens + $last->usage->outputTokens;
    }

    /**
     * @param  list<\Laravel\Ai\Messages\Message>  $messages
     */
    private function beforeTurn(array $messages): void
    {
        $state = $this->agent->state;
        $last = $messages === [] ? null : $messages[count($messages) - 1];
        // Only a new user message; a resumed approval continues its own turn.
        if (! ConversationCompactor::due($state->context_tokens) || $last === null || $last->role !== MessageRole::User) {
            return;
        }

        ($this->notify)('compaction_started', ['trigger' => Compaction::TRIGGER_AUTO, 'context_tokens' => $state->context_tokens]);

        try {
            $compaction = $this->compactor->compactStored($state, Compaction::TRIGGER_AUTO);
            if ($compaction !== null) {
                $this->dropped = min($compaction->messagesCompacted, count($messages) - 1);
                $this->summary = $compaction->summary;
            }
            ($this->notify)('compaction_finished', [
                'trigger' => Compaction::TRIGGER_AUTO,
                'messages_compacted' => $compaction === null ? 0 : $compaction->messagesCompacted,
                'through_message_id' => $compaction === null ? null : $compaction->throughMessageId,
            ]);
        } catch (Throwable $e) {
            report($e);
            ($this->notify)('compaction_failed', ['trigger' => Compaction::TRIGGER_AUTO]);
        }
    }

    /**
     * @param  list<\Laravel\Ai\Messages\Message>  $messages
     */
    private function inRun(array $messages, int $tokens): void
    {
        $cut = HistoryCut::inRun($messages, Settings::int('compaction.keep_steps', 2));
        if ($cut === null || ($this->from !== null && $cut->from <= $this->from)) {
            return;
        }

        // Only what no summary covers yet is new to this one.
        $removed = $this->from === null
            ? array_slice($cut->removed, $this->dropped)
            : array_slice($messages, $this->from, $cut->from - $this->from);
        if ($removed === []) {
            return;
        }

        ($this->notify)('compaction_started', ['trigger' => Compaction::TRIGGER_IN_RUN, 'context_tokens' => $tokens]);

        try {
            $previous = $this->summary ?? $this->agent->state->summary;
            $this->summary = $this->compactor->compactInRun($this->agent->state, $previous, $removed, $cut->kept[0]->content);
            $this->userIndex = $cut->userIndex;
            $this->from = $cut->from;
            ($this->notify)('compaction_finished', ['trigger' => Compaction::TRIGGER_IN_RUN, 'messages_compacted' => count($removed)]);
        } catch (Throwable $e) {
            report($e);
            ($this->notify)('compaction_failed', ['trigger' => Compaction::TRIGGER_IN_RUN]);
        }
    }
}

<?php

namespace PanelAlpha\AiConsole\Compaction;

use Illuminate\Support\Facades\DB;
use Laravel\Ai\Messages\Message;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use PanelAlpha\AiConsole\Support\ConsoleProvider;
use PanelAlpha\AiConsole\Support\Settings;

/**
 * Compacts a console conversation (laravel/ai#669, summarisation): the model
 * summarises the turns that leave the context, folded into the summary so
 * far, and the stored boundary moves past them. Nothing is deleted – the
 * timeline keeps every message; only what the agent is sent changes.
 *
 * The trigger is the size the provider itself reported: the input and output
 * tokens of the newest model answer (`context_tokens`), measured against the
 * context window × the threshold ({@see ConsoleProvider::contextWindow()}:
 * the panel settings first, then `ai-console.compaction.*`).
 */
final class ConversationCompactor
{
    public function __construct(
        private readonly ConsoleConversationStore $store,
        private readonly Summarizer $summarizer,
    ) {}

    public static function enabled(): bool
    {
        return Settings::bool('compaction.enabled', true);
    }

    /** The model's context window (tokens) the console measures against. */
    public static function window(): int
    {
        return app(ConsoleProvider::class)->contextWindow();
    }

    /** The share of the window at which compaction starts. */
    public static function threshold(): float
    {
        return min(max(app(ConsoleProvider::class)->compactionThreshold(), ConsoleProvider::MIN_THRESHOLD), ConsoleProvider::MAX_THRESHOLD);
    }

    /** The context size at which a conversation is compacted. */
    public static function limit(): int
    {
        return max(1000, (int) floor((float) self::window() * self::threshold()));
    }

    public static function due(int $contextTokens): bool
    {
        return self::enabled() && $contextTokens >= self::limit();
    }

    /**
     * Compact the stored turns before a new turn (or on the user's request),
     * keeping the newest `keep_turns` turns verbatim. Null when there are not
     * enough turns to cut.
     */
    public function compactStored(ConsoleConversation $state, string $trigger, ?int $keepTurns = null): ?Compaction
    {
        $keepTurns ??= Settings::int('compaction.keep_turns', 2);
        $rows = $this->store->rowsAfter($state->id, $state->compacted_through);

        $firstKept = HistoryCut::storedTurns(array_map(static fn (array $row): string => $row['role'], $rows), $keepTurns);
        if ($firstKept === null || $firstKept === 0) {
            return null;
        }

        $messages = [];
        $through = null;
        foreach ($rows as $index => $row) {
            if ($index >= $firstKept) {
                break;
            }
            $through = $row['id'];
            foreach ($row['messages'] as $message) {
                $messages[] = $message;
            }
        }

        $summary = $this->summarizer->summarize($state->summary, $messages);
        if ($summary === '') {
            return null;
        }

        return $this->record($state, $trigger, $summary, $through, count($messages));
    }

    /**
     * Compact inside a running turn: `$removed` are the messages the cut takes
     * out of what the model is sent. The summary is stored with the boundary at
     * the newest stored row (the running turn is stored when it ends), so the
     * next turn starts from it too.
     *
     * @param  list<Message>  $removed
     */
    public function compactInRun(ConsoleConversation $state, ?string $previousSummary, array $removed, ?string $currentRequest = null): string
    {
        $summary = $this->summarizer->summarize($previousSummary, $removed, $currentRequest);
        if ($summary === '') {
            return (string) $previousSummary;
        }

        $through = $this->store->latestRowId($state->id) ?? $state->compacted_through;
        $this->record($state, Compaction::TRIGGER_IN_RUN, $summary, $through, count($removed));

        return $summary;
    }

    /**
     * Store the new summary and boundary and append the compaction to the
     * conversation's history (the newest {@see Compaction::KEPT} stay), under
     * a lock on its row so that two compactions never lose one another.
     */
    private function record(ConsoleConversation $state, string $trigger, string $summary, ?string $through, int $messages): Compaction
    {
        $tokensBefore = $state->context_tokens;

        return DB::transaction(static function () use ($state, $trigger, $summary, $through, $messages, $tokensBefore): Compaction {
            $row = ConsoleConversation::query()->lockForUpdate()->findOrFail($state->id);
            $count = $row->compactions + 1;
            $compaction = new Compaction($count, $trigger, $through, $tokensBefore, $messages, $summary, now()->toIso8601String());
            $history = array_map(static fn (Compaction $entry): array => $entry->toArray(), $row->compactionHistory());
            $history[] = $compaction->toArray();

            $changes = [
                'summary' => $summary,
                'compacted_through' => $through,
                // Unknown until the provider answers the compacted context.
                'context_tokens' => 0,
                'compactions' => $count,
                'compaction_history' => array_slice($history, -Compaction::KEPT),
            ];
            $row->forceFill($changes)->save();

            // The caller's copy shows the stored state; its own unsaved changes stay.
            $state->forceFill([...$changes, 'updated_at' => $row->updated_at])->syncOriginalAttributes([...array_keys($changes), 'updated_at']);

            return $compaction;
        });
    }
}

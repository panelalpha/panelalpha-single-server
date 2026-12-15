<?php

namespace PanelAlpha\AiConsole\Compaction;

use PanelAlpha\ClientArea\Support\Payload;

/**
 * One compaction of a console conversation, an entry of its
 * `compaction_history`: what started it (`auto` before a turn, `in_run`
 * between the steps of a turn, `manual`), the newest stored message it covers
 * and the summary the model wrote. `id` is the conversation's own count of
 * compactions at the time (1, 2, …): it stays when older entries leave the
 * history ({@see self::KEPT}).
 */
final class Compaction
{
    public const TRIGGER_AUTO = 'auto';

    public const TRIGGER_IN_RUN = 'in_run';

    public const TRIGGER_MANUAL = 'manual';

    /** The entries a conversation keeps (each carries its summary); the oldest leave first. */
    public const KEPT = 20;

    public function __construct(
        public readonly int $id,
        public readonly string $trigger,
        public readonly ?string $throughMessageId,
        public readonly int $tokensBefore,
        public readonly int $messagesCompacted,
        public readonly string $summary,
        public readonly ?string $createdAt,
    ) {}

    /**
     * An entry as stored; null when it carries no id.
     *
     * @param  array<array-key, mixed>  $entry
     */
    public static function fromArray(array $entry): ?self
    {
        $id = Payload::int($entry['id'] ?? null);
        if ($id === null) {
            return null;
        }

        return new self(
            $id,
            Payload::nullableString($entry['trigger'] ?? null) ?? self::TRIGGER_AUTO,
            Payload::nullableString($entry['through_message_id'] ?? null),
            Payload::int($entry['tokens_before'] ?? null) ?? 0,
            Payload::int($entry['messages_compacted'] ?? null) ?? 0,
            Payload::nullableString($entry['summary'] ?? null) ?? '',
            Payload::nullableString($entry['created_at'] ?? null),
        );
    }

    /**
     * @return array{id: int, trigger: string, through_message_id: string|null, tokens_before: int, messages_compacted: int, summary: string, created_at: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'trigger' => $this->trigger,
            'through_message_id' => $this->throughMessageId,
            'tokens_before' => $this->tokensBefore,
            'messages_compacted' => $this->messagesCompacted,
            'summary' => $this->summary,
            'created_at' => $this->createdAt,
        ];
    }
}

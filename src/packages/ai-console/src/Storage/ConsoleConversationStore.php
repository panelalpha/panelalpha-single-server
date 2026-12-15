<?php

namespace PanelAlpha\AiConsole\Storage;

use Illuminate\Support\Collection;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Storage\DatabaseConversationStore;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * laravel/ai's own store, read from a compaction boundary on: the console
 * sends the stored turns after the last compaction as messages and the summary
 * of the turns before it in the instructions. Writing stays the SDK's.
 */
class ConsoleConversationStore extends DatabaseConversationStore
{
    /**
     * The stored rows after `$afterId` (uuid7, so newer rows sort higher),
     * oldest first, as `[id, role, messages]`.
     *
     * @return list<array{id: string, role: string, messages: list<Message>}>
     */
    public function rowsAfter(string $conversationId, ?string $afterId, int $limit = 500): array
    {
        $records = $this->table($this->messagesTable())
            ->where('conversation_id', $conversationId)
            ->when($afterId !== null, fn ($query) => $query->where('id', '>', $afterId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        return array_values($records->map(fn (object $record): array => [
            'id' => (string) $record->id,
            'role' => (string) $record->role,
            'messages' => array_values($record->role === 'user'
                ? [$this->userMessageFrom($record)]
                : $this->assistantTurnFrom($record)),
        ])->all());
    }

    /**
     * The messages after `$afterId`, as the agent sends them.
     *
     * @return Collection<int, Message>
     */
    public function messagesAfter(string $conversationId, ?string $afterId, int $limit = 500): Collection
    {
        return collect($this->rowsAfter($conversationId, $afterId, $limit))
            ->flatMap(fn (array $row): array => $row['messages'])
            ->values();
    }

    /** The id of the newest stored row, or null for an empty conversation. */
    public function latestRowId(string $conversationId): ?string
    {
        return Settings::asString($this->table($this->messagesTable())
            ->where('conversation_id', $conversationId)
            ->orderByDesc('id')
            ->value('id'));
    }

    /**
     * The conversation's newest message when it is a user message no answer
     * followed (the prompt of a failed turn): its id, text and attachments.
     *
     * @return array{id: string, content: string, attachments: list<array<string, mixed>>}|null
     */
    public function unansweredUserMessage(string $conversationId): ?array
    {
        $row = $this->table($this->messagesTable())
            ->where('conversation_id', $conversationId)
            ->orderByDesc('id')
            ->first(['id', 'role', 'content', 'attachments']);
        if ($row === null || Settings::asString($row->role ?? null) !== 'user') {
            return null;
        }

        return [
            'id' => Settings::asString($row->id ?? null) ?? '',
            'content' => Settings::asString($row->content ?? null) ?? '',
            'attachments' => Payload::objects(json_decode(Settings::asString($row->attachments ?? null) ?? '[]', true)),
        ];
    }

    public function forgetMessage(string $conversationId, string $messageId): void
    {
        $this->table($this->messagesTable())->where('conversation_id', $conversationId)->where('id', $messageId)->delete();
    }

    /** Whether a user message was stored in the conversation since the given time. */
    public function userMessageSince(string $conversationId, \DateTimeInterface $since): bool
    {
        return $this->table($this->messagesTable())
            ->where('conversation_id', $conversationId)
            ->where('role', 'user')
            ->where('created_at', '>=', $since)
            ->exists();
    }

    public function messagesTableName(): string
    {
        return $this->messagesTable();
    }

    public function conversationsTableName(): string
    {
        return $this->conversationsTable();
    }
}

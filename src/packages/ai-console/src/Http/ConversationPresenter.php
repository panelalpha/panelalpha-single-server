<?php

namespace PanelAlpha\AiConsole\Http;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use PanelAlpha\AiConsole\Compaction\Compaction;
use PanelAlpha\AiConsole\Compaction\ConversationCompactor;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Storage\ConsoleConversationStore;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * The console's view of a conversation: laravel/ai's stored rows turned into
 * the timeline the console renders (text, steps with their tool calls, the
 * images), plus the console's own state (running turn, compactions, context).
 */
final class ConversationPresenter
{
    /** Stored rows a page of the thread carries (the newest page comes with the detail). */
    public const PAGE_ROWS = 30;

    public const MAX_PAGE_ROWS = 100;

    /** Older rows a page reaches back so that it starts at a user message (never mid-turn). */
    private const PAGE_REACH = 50;

    /** Characters of a tool result a page carries; the whole one comes from {@see self::toolCall()}. */
    public const RESULT_CHARS = 1500;

    /** Bytes of a tool result {@see self::toolCall()} answers at most. */
    public const FULL_RESULT_BYTES = 200000;

    /** The prefix laravel/ai gives MCP tool names. */
    private const MCP_PREFIX = 'mcp_tools_';

    public function __construct(private readonly ConsoleConversationStore $store) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(ConsoleConversation $state, ?Conversation $conversation = null): array
    {
        $conversation ??= Conversation::query()->find($state->id);

        return [
            'id' => $state->id,
            'title' => Payload::nullableString($conversation?->getAttribute('title')) ?? '',
            'status' => self::status($state),
            'allowed_tools' => $state->allowedTools(),
            // The same tools with when each was allowed (the Permissions tab).
            'allowed_tool_grants' => $state->toolGrants(),
            'created_at' => self::date($conversation?->getAttribute('created_at') ?? $state->created_at),
            'updated_at' => self::date($conversation?->getAttribute('updated_at') ?? $state->updated_at),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(ConsoleConversation $state): array
    {
        $limit = ConversationCompactor::limit();
        $window = ConversationCompactor::window();
        $page = $this->page($state, null);

        $failed = self::status($state) === ConsoleConversation::STATUS_FAILED;
        $code = $failed ? $state->last_error_code : null;

        return [
            ...$this->summary($state),
            'error' => $failed ? ($state->last_error ?? 'The turn did not finish.') : null,
            // What the page acts on next to the message (`panelalpha_ai_limit_reached`), and whether it offers the upgrade there.
            'error_code' => $code,
            'upgrade' => ConsoleTurns::upgradeOffered($code),
            'invocation_id' => $state->invocation_id,
            // Every stored message of the conversation (the thread carries a page of them).
            'message_count' => ConversationMessage::query()->where('conversation_id', $state->id)->count(),
            'context' => [
                'tokens' => $state->context_tokens,
                'window' => $window,
                'compact_at' => $limit,
                'percent' => $window > 0 ? min(100, (int) round($state->context_tokens * 100 / $window)) : 0,
                'compactions' => $state->compactions,
                'input_tokens' => $state->input_tokens,
                'output_tokens' => $state->output_tokens,
            ],
            // The newest page of the thread; `GET …/messages?before=<cursor>` reads the older ones.
            ...$page,
            'pending_approvals' => array_map(static fn ($approval): array => [
                'id' => $approval->id,
                'tool' => self::toolName($approval->tool),
                'arguments' => $approval->arguments,
                'reason' => $approval->reason,
                // "Allow for this chat" may be offered (a tool matching `never_grant` always asks).
                'grantable' => ConsoleApprovals::grantable(ConsoleApprovals::grantNames($approval->tool, $approval->arguments)),
            ], $this->pendingApprovals($state)),
        ];
    }

    /**
     * A page of the thread: the newest `$limit` stored rows before `$before`
     * (all of them when null), oldest first. A page starts at a user message,
     * so an answer is never cut from its question: it reaches back up to
     * {@see self::PAGE_REACH} rows for it. `cursor` is the page's oldest row
     * (the next page's `before`), `has_more` whether older rows exist, and
     * `compactions` the ones that place in this page – each compaction comes
     * with exactly one page: the one holding the row it ran through, or the
     * oldest page for one that names no row in the conversation.
     *
     * @return array{messages: list<array<string, mixed>>, has_more: bool, cursor: string|null, compactions: list<array<string, mixed>>}
     */
    public function page(ConsoleConversation $state, ?string $before, int $limit = self::PAGE_ROWS): array
    {
        $limit = max(1, min($limit, self::MAX_PAGE_ROWS));
        $heads = ConversationMessage::query()
            ->where('conversation_id', $state->id)
            ->when($before !== null, static fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($limit + self::PAGE_REACH)
            ->get(['id', 'role']);

        $ids = [];
        $role = null;
        foreach ($heads as $head) {
            if (count($ids) >= $limit && $role === 'user') {
                break;
            }
            $ids[] = Payload::string($head->getKey());
            $role = Payload::string($head->getAttribute('role'));
        }
        $oldest = $ids === [] ? null : $ids[count($ids) - 1];
        $hasMore = $oldest !== null && ConversationMessage::query()->where('conversation_id', $state->id)->where('id', '<', $oldest)->exists();

        $records = ConversationMessage::query()->where('conversation_id', $state->id)->whereIn('id', $ids)->orderBy('id')->get();

        return [
            'messages' => array_values($records->map(fn (ConversationMessage $record): array => $this->message($state, $record))->all()),
            'has_more' => $hasMore,
            'cursor' => $oldest,
            'compactions' => $this->compactions($state, $before, $oldest, $hasMore),
        ];
    }

    /**
     * One tool call of a stored message with its whole result (up to
     * {@see self::FULL_RESULT_BYTES}); null when the message or the call is
     * not in the conversation.
     *
     * @return array{id: string, tool: string, arguments: array<array-key, mixed>, result: string|null, result_truncated: bool, images: list<string>}|null
     */
    public function toolCall(ConsoleConversation $state, string $messageId, string $callId): ?array
    {
        $record = ConversationMessage::query()->where('conversation_id', $state->id)->whereKey($messageId)->first();
        if (! $record instanceof ConversationMessage) {
            return null;
        }

        foreach (Payload::objects($record->getAttribute('steps')) as $step) {
            foreach (Payload::objects($step['tool_calls'] ?? null) as $call) {
                if ((Payload::nullableString($call['id'] ?? null) ?? '') !== $callId) {
                    continue;
                }
                $text = array_key_exists('result', $call) ? self::text($call['result']) : null;

                return [
                    'id' => $callId,
                    'tool' => self::toolName(Payload::nullableString($call['name'] ?? null) ?? ''),
                    // Whole: the Activity tab carries them cut.
                    'arguments' => self::arr($call['arguments'] ?? null),
                    'result' => $text === null ? null : mb_strcut($text, 0, self::FULL_RESULT_BYTES, 'UTF-8'),
                    'result_truncated' => $text !== null && strlen($text) > self::FULL_RESULT_BYTES,
                    'images' => $text === null ? [] : $this->images($state, $text),
                ];
            }
        }

        return null;
    }

    /**
     * The compactions that place in a page ({@see self::page()}): the row they
     * ran through is in it (from its oldest row up to `$before`), or the page is
     * the oldest and they name no row in it or before it.
     *
     * @return list<array<string, mixed>>
     */
    private function compactions(ConsoleConversation $state, ?string $before, ?string $oldest, bool $hasMore): array
    {
        $placed = array_filter($state->compactionHistory(), static function (Compaction $compaction) use ($before, $oldest, $hasMore): bool {
            $through = $compaction->throughMessageId;
            if ($oldest === null) {
                return $before === null;
            }
            if ($through === null || strcmp($through, $oldest) < 0) {
                return ! $hasMore;
            }

            return $before === null || strcmp($through, $before) < 0;
        });

        return array_values(array_map(static fn (Compaction $compaction): array => [
            'id' => $compaction->id,
            'trigger' => $compaction->trigger,
            'through_message_id' => $compaction->throughMessageId,
            'tokens_before' => $compaction->tokensBefore,
            'messages_compacted' => $compaction->messagesCompacted,
            'summary' => $compaction->summary,
            'created_at' => self::date($compaction->createdAt),
        ], $placed));
    }

    /**
     * laravel/ai's stored turn (`ConversationMessage`, its JSON columns cast).
     *
     * @return array<string, mixed>
     */
    private function message(ConsoleConversation $state, ConversationMessage $record): array
    {
        $meta = self::arr($record->getAttribute('meta'));
        $steps = Payload::objects($record->getAttribute('steps'));

        return [
            'id' => Payload::string($record->getKey()),
            'role' => Payload::string($record->getAttribute('role')),
            'content' => Payload::string($record->getAttribute('content')),
            'status' => self::messageStatus($record->getAttribute('status')),
            'error' => Payload::nullableString($meta['error'] ?? null),
            'created_at' => self::date($record->getAttribute('created_at')),
            'attachments' => $this->attachments($state, self::arr($record->getAttribute('attachments'))),
            'steps' => array_map(fn (array $step): array => $this->step($state, $step), $steps),
            'usage' => self::arr($record->getAttribute('usage')),
            // The turn used every step it had (`ai-console.max_steps`): the user may tell it to go on.
            'step_limit' => self::ranOutOfSteps($steps),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $step
     * @return array<string, mixed>
     */
    private function step(ConsoleConversation $state, array $step): array
    {
        $calls = [];
        foreach (Payload::objects($step['tool_calls'] ?? null) as $call) {
            $answered = array_key_exists('result', $call);
            $text = $answered ? self::text($call['result']) : null;

            $calls[] = [
                'id' => Payload::nullableString($call['id'] ?? null) ?? '',
                'tool' => self::toolName(Payload::nullableString($call['name'] ?? null) ?? ''),
                'arguments' => self::arr($call['arguments'] ?? null),
                // Clipped: the thread shows the start, the whole result is read when the call is opened.
                'result' => $text === null ? null : Str::limit($text, self::RESULT_CHARS, ''),
                'result_truncated' => $text !== null && mb_strlen($text) > self::RESULT_CHARS,
                'images' => $text === null ? [] : $this->images($state, $text),
                'failed' => ($call['failed'] ?? false) === true,
                'denied' => ($call['denied'] ?? false) === true,
                'pending' => ! $answered && array_key_exists('approval_reason', $call),
                'approval_reason' => Payload::nullableString($call['approval_reason'] ?? null),
            ];
        }

        return [
            'content' => Payload::nullableString($step['content'] ?? null) ?? '',
            'reasoning' => Payload::nullableString($step['reasoning'] ?? null) ?? '',
            'tool_calls' => $calls,
        ];
    }

    /**
     * The URLs of the images a tool result names (`[image:<name>]`).
     *
     * @return list<string>
     */
    private function images(ConsoleConversation $state, string $text): array
    {
        preg_match_all('/\[image:((?:upload|tool)-[0-9a-f-]{36}\.(?:png|jpg|gif|webp))\]/', $text, $matches);

        return array_values(array_map(static fn (string $name): string => self::fileUrl($state->id, $name), array_unique($matches[1])));
    }

    /**
     * @param  array<array-key, mixed>  $attachments
     * @return list<array{name: string, url: string}>
     */
    private function attachments(ConsoleConversation $state, array $attachments): array
    {
        $files = [];
        foreach (Payload::objects($attachments) as $attachment) {
            $path = Payload::nullableString($attachment['path'] ?? null) ?? '';
            if (! str_starts_with($path, ConsoleFiles::directory($state->id).'/')) {
                continue;
            }
            $name = basename($path);
            $files[] = ['name' => $name, 'url' => self::fileUrl($state->id, $name)];
        }

        return $files;
    }

    public static function fileUrl(string $conversationId, string $name): string
    {
        return '/api/ai-console/conversations/'.$conversationId.'/files/'.$name;
    }

    /** The status the console shows: a turn whose worker died long ago is failed. */
    public static function status(ConsoleConversation $state): string
    {
        $stale = Settings::int('stale_after_minutes', 35);
        if ($state->isBusy() && $state->running_since !== null && $state->running_since->lt(now()->subMinutes($stale))) {
            return ConsoleConversation::STATUS_FAILED;
        }
        if ($state->status === ConsoleConversation::STATUS_QUEUED && $state->running_since === null && $state->updated_at?->lt(now()->subMinutes($stale))) {
            return ConsoleConversation::STATUS_FAILED;
        }

        return $state->status;
    }

    private static function messageStatus(mixed $status): string
    {
        return $status instanceof MessageStatus ? $status->value : Payload::string($status);
    }

    /**
     * The calls waiting for the user, only while the conversation waits: once
     * the decisions are sent, laravel/ai keeps the paused row as it was until
     * the resumed job records them, and those calls are no longer the user's.
     *
     * @return list<\Laravel\Ai\Approvals\PendingApproval>
     */
    private function pendingApprovals(ConsoleConversation $state): array
    {
        return self::status($state) === ConsoleConversation::STATUS_AWAITING_APPROVAL
            ? $this->store->pendingApprovalsFor($state->id)
            : [];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private static function ranOutOfSteps(array $steps): bool
    {
        $last = $steps === [] ? [] : $steps[count($steps) - 1];
        foreach (Payload::objects($last['tool_calls'] ?? null) as $call) {
            if (($call['result'] ?? null) === ConsoleTurns::STEP_LIMIT_RESULT) {
                return true;
            }
        }

        return false;
    }

    public static function toolName(string $name): string
    {
        return str_starts_with($name, self::MCP_PREFIX) ? substr($name, strlen(self::MCP_PREFIX)) : $name;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value) && ! $value instanceof \DateTimeInterface) {
            return null;
        }
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}

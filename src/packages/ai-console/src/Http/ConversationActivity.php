<?php

namespace PanelAlpha\AiConsole\Http;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Ai\Models\ConversationMessage;
use PanelAlpha\AiConsole\Files\ConsoleFiles;
use PanelAlpha\AiConsole\Models\ConsoleConversation;
use PanelAlpha\AiConsole\Models\ConsoleToolDecision;
use PanelAlpha\AiConsole\Runs\ConsoleTurns;
use PanelAlpha\AiConsole\Support\ConsoleApprovals;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * A conversation's Activity and Files tabs, read from laravel/ai's stored
 * messages: every tool call (how it ended and how it was let run) and every
 * image of the conversation (the user's uploads, the images tools answered
 * with).
 *
 * How a call was let run: a call that waited for the user carries
 * `approval_reason` in its stored step, and laravel/ai marks a rejected one
 * `denied` (with the user's reason in its result); a call that ran without
 * asking has the reason the console kept when it judged the call
 * (`ai_console_tool_decisions`), or none from before that was kept.
 */
final class ConversationActivity
{
    /** Calls a page of the Activity tab carries. */
    public const PAGE_SIZE = 25;

    public const MAX_PAGE_SIZE = 100;

    /** Characters of an argument value a row carries (the whole call comes from `…/tool-calls/{call}`). */
    private const ARGUMENT_CHARS = 300;

    public const STATUS_OK = 'ok';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PENDING = 'pending';

    public const STATUS_SKIPPED = 'skipped';

    /** The user approved the call on its card. */
    public const DECIDED_APPROVED = 'approved';

    /** The user rejected the call on its card. */
    public const DECIDED_REJECTED = 'rejected';

    /** The call waits for the user. */
    public const DECIDED_WAITING = 'waiting';

    private const IMAGE_MARKER = '/\[image:((?:upload|tool)-[0-9a-f-]{36}\.(?:png|jpg|gif|webp))\]/';

    public function __construct(private readonly ConsoleFiles $files) {}

    /**
     * A page of the conversation's tool calls, newest first, those whose tool,
     * arguments or reason hold every word of `$search`.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public function page(ConsoleConversation $state, int $page = 1, int $perPage = self::PAGE_SIZE, ?string $search = null): array
    {
        $perPage = max(1, min($perPage, self::MAX_PAGE_SIZE));
        $calls = $this->matching($this->calls($state), $search);
        $total = count($calls);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, $page);

        return [
            'data' => array_slice($calls, ($page - 1) * $perPage, $perPage),
            'meta' => ['current_page' => $page, 'last_page' => $lastPage, 'per_page' => $perPage, 'total' => $total],
        ];
    }

    /**
     * Every tool call of the conversation, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function calls(ConsoleConversation $state): array
    {
        $kept = ConsoleToolDecision::query()->where('conversation_id', $state->id)->get()->keyBy('tool_call_id');

        $calls = [];
        foreach ($this->rows($state, 'assistant', ['id', 'steps', 'created_at']) as $row) {
            $messageId = Payload::string($row->getKey());
            foreach (Payload::objects($row->getAttribute('steps')) as $step) {
                foreach (Payload::objects($step['tool_calls'] ?? null) as $call) {
                    $id = Payload::nullableString($call['id'] ?? null) ?? '';
                    $decision = $kept->get($id);
                    $calls[] = $this->call($messageId, $call, $decision instanceof ConsoleToolDecision ? $decision : null, $row->getAttribute('created_at'));
                }
            }
        }

        return array_reverse($calls);
    }

    /**
     * The conversation's images, newest first: the ones the user attached to
     * a message and the ones tools answered with (a site preview's
     * screenshot), each once; a file no longer on the disk is left out.
     *
     * @return list<array{name: string, url: string, source: string, tool: string|null, message_id: string, tool_call_id: string|null, created_at: string|null}>
     */
    public function files(ConsoleConversation $state): array
    {
        $directory = ConsoleFiles::directory($state->id).'/';
        $files = [];
        foreach ($this->rows($state, null, ['id', 'role', 'attachments', 'steps', 'created_at']) as $row) {
            $messageId = Payload::string($row->getKey());
            $at = self::date($row->getAttribute('created_at'));

            foreach (Payload::objects($row->getAttribute('attachments')) as $attachment) {
                $path = Payload::nullableString($attachment['path'] ?? null) ?? '';
                if (str_starts_with($path, $directory)) {
                    $files[basename($path)] ??= ['source' => 'upload', 'tool' => null, 'message_id' => $messageId, 'tool_call_id' => null, 'created_at' => $at];
                }
            }

            foreach (Payload::objects($row->getAttribute('steps')) as $step) {
                foreach (Payload::objects($step['tool_calls'] ?? null) as $call) {
                    $result = $call['result'] ?? null;
                    if (! is_string($result)) {
                        continue;
                    }
                    preg_match_all(self::IMAGE_MARKER, $result, $matches);
                    foreach ($matches[1] as $name) {
                        $files[$name] ??= [
                            'source' => 'tool',
                            'tool' => ConversationPresenter::toolName(Payload::nullableString($call['name'] ?? null) ?? ''),
                            'message_id' => $messageId,
                            'tool_call_id' => Payload::nullableString($call['id'] ?? null),
                            'created_at' => $at,
                        ];
                    }
                }
            }
        }

        $list = [];
        foreach ($files as $name => $file) {
            $name = (string) $name;
            if ($this->files->path($state->id, $name) !== null) {
                $list[] = ['name' => $name, 'url' => ConversationPresenter::fileUrl($state->id, $name), ...$file];
            }
        }

        return array_reverse($list);
    }

    /**
     * @param  array<array-key, mixed>  $call  laravel/ai's stored tool call
     * @return array<string, mixed>
     */
    private function call(string $messageId, array $call, ?ConsoleToolDecision $kept, mixed $rowTime): array
    {
        $answered = array_key_exists('result', $call);
        $result = $answered ? self::text($call['result']) : null;
        $gated = array_key_exists('approval_reason', $call);
        $denied = ($call['denied'] ?? false) === true;
        $failed = ($call['failed'] ?? false) === true;

        $status = match (true) {
            $denied => self::STATUS_REJECTED,
            $failed => self::STATUS_FAILED,
            ! $answered => $gated ? self::STATUS_PENDING : self::STATUS_SKIPPED,
            $result === ConsoleTurns::STEP_LIMIT_RESULT => self::STATUS_SKIPPED,
            default => self::STATUS_OK,
        };

        $decision = match (true) {
            $gated && $denied => self::DECIDED_REJECTED,
            $gated && ! $answered => self::DECIDED_WAITING,
            $gated => self::DECIDED_APPROVED,
            // A rejection that names no waiting call (laravel/ai settles a call a turn left behind as rejected).
            $denied => self::DECIDED_REJECTED,
            default => $kept?->decision,
        };

        $reason = null;
        if ($denied && $result !== null && str_starts_with($result, ConsoleTurns::REJECTED_WITH_REASON)) {
            $reason = trim(substr($result, strlen(ConsoleTurns::REJECTED_WITH_REASON)));
        }

        return [
            'id' => Payload::nullableString($call['id'] ?? null) ?? '',
            'message_id' => $messageId,
            'tool' => ConversationPresenter::toolName(Payload::nullableString($call['name'] ?? null) ?? ''),
            'arguments' => self::clip(self::arr($call['arguments'] ?? null)),
            'status' => $status,
            'decision' => in_array($decision, [
                self::DECIDED_APPROVED, self::DECIDED_REJECTED, self::DECIDED_WAITING,
                ConsoleApprovals::RAN_AUTO_APPROVED, ConsoleApprovals::RAN_ALLOWED, ConsoleApprovals::RAN_NOT_NEEDED,
            ], true) ? $decision : null,
            'reason' => $reason === '' ? null : $reason,
            'approval_reason' => Payload::nullableString($call['approval_reason'] ?? null),
            'has_images' => $result !== null && preg_match(self::IMAGE_MARKER, $result) === 1,
            'at' => self::date($kept->created_at ?? $rowTime),
        ];
    }

    /**
     * The calls whose tool, arguments or reason hold every word of the search (case-insensitive).
     *
     * @param  list<array<string, mixed>>  $calls
     * @return list<array<string, mixed>>
     */
    private function matching(array $calls, ?string $search): array
    {
        $words = preg_split('/\s+/', mb_strtolower(trim((string) $search))) ?: [];
        $words = array_values(array_filter($words, static fn (string $word): bool => $word !== ''));
        if ($words === []) {
            return $calls;
        }

        return array_values(array_filter($calls, static function (array $call) use ($words): bool {
            $haystack = mb_strtolower(implode(' ', [
                Payload::string($call['tool'] ?? ''),
                str_replace('_', ' ', Payload::string($call['tool'] ?? '')),
                (string) json_encode($call['arguments'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                Payload::string($call['reason'] ?? ''),
                Payload::string($call['decision'] ?? ''),
            ]));
            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * The conversation's stored rows (one role, or all), oldest first.
     *
     * @param  list<string>  $columns
     * @return Collection<int, ConversationMessage>
     */
    private function rows(ConsoleConversation $state, ?string $role, array $columns): Collection
    {
        return ConversationMessage::query()
            ->where('conversation_id', $state->id)
            ->when($role !== null, static fn ($query) => $query->where('role', $role))
            ->orderBy('id')
            ->get($columns);
    }

    /**
     * The arguments with every long string cut (a file's content, a script): the row names the call, the details read it whole.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<array-key, mixed>
     */
    private static function clip(array $arguments): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            is_string($value) => Str::limit($value, self::ARGUMENT_CHARS),
            is_array($value) => self::clip($value),
            default => $value,
        }, $arguments);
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
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->toIso8601String();
        }
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}

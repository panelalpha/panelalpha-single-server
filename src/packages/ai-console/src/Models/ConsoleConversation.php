<?php

namespace PanelAlpha\AiConsole\Models;

use Illuminate\Database\Eloquent\Model;
use PanelAlpha\AiConsole\Compaction\Compaction;
use PanelAlpha\AiConsole\Support\Settings;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * A console conversation's state next to laravel/ai's `agent_conversations`
 * row of the same id: its owner, the running turn, the compaction (with its
 * history, {@see Compaction}) and the tools the user allowed for it ({@see \PanelAlpha\AiConsole\Support\ToolGrants}).
 *
 * @property string $id
 * @property int $user_id
 * @property string $status
 * @property list<string>|null $allowed_tools the tools allowed for this conversation (Engine names without `mcp_tools_`, panel tool names)
 * @property array<string, string>|null $allowed_tools_at when each allowed tool was allowed (tool name => ISO 8601 time)
 * @property string|null $invocation_id
 * @property \Illuminate\Support\Carbon|null $running_since
 * @property string|null $last_error
 * @property string|null $last_error_code what the page acts on next to `last_error` ({@see \PanelAlpha\AiConsole\Runs\ConsoleTurns::errorCode()})
 * @property string|null $summary
 * @property string|null $compacted_through
 * @property int $context_tokens
 * @property int $compactions every compaction the conversation had (the newest entry's id)
 * @property list<array<string, mixed>>|null $compaction_history the newest {@see Compaction::KEPT} compactions, oldest first
 * @property int $input_tokens
 * @property int $output_tokens
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
final class ConsoleConversation extends Model
{
    public const STATUS_IDLE = 'idle';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPACTING = 'compacting';

    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';

    public const STATUS_FAILED = 'failed';

    /** The statuses in which a new turn may not start. */
    public const BUSY = [self::STATUS_QUEUED, self::STATUS_RUNNING, self::STATUS_COMPACTING];

    protected $table = 'ai_console_conversations';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $attributes = [
        'status' => self::STATUS_IDLE,
        'context_tokens' => 0,
        'compactions' => 0,
        'input_tokens' => 0,
        'output_tokens' => 0,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'allowed_tools' => 'array',
            'allowed_tools_at' => 'array',
            'compaction_history' => 'array',
            'running_since' => 'datetime',
            'context_tokens' => 'integer',
            'compactions' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
        ];
    }

    /**
     * The compactions the conversation keeps, oldest first.
     *
     * @return list<Compaction>
     */
    public function compactionHistory(): array
    {
        $entries = [];
        foreach (Payload::objects($this->compaction_history) as $entry) {
            $compaction = Compaction::fromArray($entry);
            if ($compaction !== null) {
                $entries[] = $compaction;
            }
        }

        return $entries;
    }

    /**
     * The tool names allowed for this conversation.
     *
     * @return list<string>
     */
    public function allowedTools(): array
    {
        return Settings::asStrings($this->allowed_tools);
    }

    /**
     * The allowed tools with the time each was allowed (null: allowed before
     * the time was kept), in the order they were allowed.
     *
     * @return list<array{tool: string, granted_at: string|null}>
     */
    public function toolGrants(): array
    {
        $times = is_array($this->allowed_tools_at) ? $this->allowed_tools_at : [];

        return array_map(static fn (string $tool): array => [
            'tool' => $tool,
            'granted_at' => is_string($times[$tool] ?? null) ? $times[$tool] : null,
        ], $this->allowedTools());
    }

    public function isBusy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }
}

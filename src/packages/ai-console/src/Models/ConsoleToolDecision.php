<?php

namespace PanelAlpha\AiConsole\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Why one tool call of a console conversation ran without asking the user
 * ({@see \PanelAlpha\AiConsole\Support\ConsoleApprovals::judge()}), kept for
 * the Activity tab: the first judgement of the call counts.
 *
 * @property int $id
 * @property string $conversation_id
 * @property string $tool_call_id
 * @property string $decision `auto_approved`, `allowed` or `not_needed`
 * @property \Illuminate\Support\Carbon|null $created_at
 */
final class ConsoleToolDecision extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_console_tool_decisions';

    protected $guarded = [];
}

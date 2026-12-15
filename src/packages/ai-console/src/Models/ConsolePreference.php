<?php

namespace PanelAlpha\AiConsole\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A user's own AI Console preferences (`ai_console_preferences`, one row per
 * user; a user without one has the defaults).
 *
 * @property int $user_id
 * @property bool $auto_approve the agent's tool calls run without an approval card
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
final class ConsolePreference extends Model
{
    protected $table = 'ai_console_preferences';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $attributes = [
        'auto_approve' => false,
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'auto_approve' => 'boolean',
        ];
    }

    /** Whether the user turned auto-approve on, read fresh. */
    public static function autoApprove(int $userId): bool
    {
        return self::query()->whereKey($userId)->where('auto_approve', true)->exists();
    }

    public static function setAutoApprove(int $userId, bool $on): self
    {
        return self::query()->updateOrCreate(['user_id' => $userId], ['auto_approve' => $on]);
    }
}

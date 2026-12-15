<?php

namespace PanelAlpha\ClientArea\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An Engine token the panel once called an Engine with on a user's behalf:
 * one per user, Engine and kind (`rest` an Engine API token, `mcp` an Engine
 * MCP token), scoped to the projects the user reached on that Engine. None is
 * minted any more; the ones left are retired
 * ({@see \PanelAlpha\ClientArea\UserApi\BackingTokens::retire()}).
 *
 * @property int $id
 * @property int $user_id
 * @property int $engine_id
 * @property string $kind
 * @property int $engine_token_id
 * @property string $token the Engine's plain text, encrypted at rest
 * @property list<string> $projects the scope last pushed to the Engine
 */
class UserEngineToken extends Model
{
    protected $fillable = [
        'user_id',
        'engine_id',
        'kind',
        'engine_token_id',
        'token',
        'projects',
    ];

    /** @var list<string> */
    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'engine_id' => 'integer',
            'engine_token_id' => 'integer',
            'token' => 'encrypted',
            'projects' => 'array',
        ];
    }
}

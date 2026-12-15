<?php

namespace PanelAlpha\Community\ApiAccess;

use Illuminate\Database\Eloquent\Model;

/**
 * One Engine REST API token the panel minted for its owner for the retired
 * `<panel>/api/engine`. The Engine owns the token; the panel keeps the record
 * only until {@see \PanelAlpha\Community\Console\RetireEngineApiTokensCommand}
 * has deleted it there.
 *
 * @property int $id
 * @property int $user_id
 * @property int $engine_id
 * @property int $engine_token_id
 * @property string $name
 * @property string $token_digest SHA-256 of the plain-text token
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class EngineApiToken extends Model
{
    protected $fillable = [
        'user_id',
        'engine_id',
        'engine_token_id',
        'name',
        'token_digest',
    ];

    /** @var list<string> */
    protected $hidden = ['token_digest'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'engine_id' => 'integer',
            'engine_token_id' => 'integer',
        ];
    }
}

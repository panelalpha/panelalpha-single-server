<?php

namespace PanelAlpha\ClientArea\McpOAuth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use PanelAlpha\ClientArea\Models\McpToken;

/**
 * The Engine MCP token an OAuth connection (Passport client id, panel user
 * id) was given before connections became user MCP keys. No new one is made:
 * the connection's next call moves it onto a key ({@see McpOAuthTokens}).
 * Encrypted at rest; only ever sent to the Engine.
 *
 * @property int $id
 * @property string $oauth_client_id
 * @property int $user_id
 * @property int $mcp_token_id
 * @property string $engine_token
 * @property-read McpToken|null $mcpToken
 */
class McpOAuthEngineToken extends Model
{
    protected $table = 'mcp_oauth_engine_tokens';

    protected $fillable = ['oauth_client_id', 'user_id', 'mcp_token_id', 'engine_token'];

    /** @var list<string> */
    protected $hidden = ['engine_token'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'mcp_token_id' => 'integer',
            'engine_token' => 'encrypted',
        ];
    }

    /**
     * The Connect AI token row; soft-deleted (the user deleted the token on the
     * Connect AI page) reads as null, which ends the client's access.
     *
     * @return BelongsTo<McpToken, $this>
     */
    public function mcpToken(): BelongsTo
    {
        return $this->belongsTo(McpToken::class, 'mcp_token_id');
    }
}

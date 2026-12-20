<?php

namespace PanelAlpha\ApiLogs;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Facades\Config;

/**
 * One call an API token made through the panel: an MCP tool call through
 * `<panel>/mcp` or a REST call through `<panel>/api/engine` or with a key on
 * `<panel>/api`, by a user's token, or an admin's call through the Admin
 * Area API. The token's name is kept, so the row outlives the token. Written
 * through {@see ApiActivityRecorder}, pruned after `api-logs.retention_days`
 * (default {@see self::RETENTION_DAYS}).
 *
 * @property int $id
 * @property string $kind {@see self::KIND_MCP} or {@see self::KIND_REST}
 * @property string $token_type {@see self::TOKEN_MCP}, {@see self::TOKEN_OAUTH}, {@see self::TOKEN_REST}, {@see self::TOKEN_USER} or {@see self::TOKEN_ADMIN}
 * @property int|null $token_id the panel's token row: `mcp_tokens` for MCP, `engine_api_tokens` for REST, `user_api_tokens` for a user token, the admin's personal access token
 * @property string $token_name the token's name, an OAuth connection's client name
 * @property int|null $user_id the user whose token it was; null for an admin's call
 * @property int|null $admin_id the admin whose token it was; null for a user's call
 * @property string|null $actor_name the admin's name when the call was made, kept after the admin is deleted
 * @property string|null $actor_email the admin's e-mail when the call was made, kept after the admin is deleted
 * @property int $engine_id the server the call went to; 0 for a call the panel answered across servers
 * @property string|null $project the project's Engine username, when the call named one
 * @property string|null $action the MCP tool, or the matched REST operation key
 * @property string|null $method REST, and `POST` for a user MCP token
 * @property string|null $path REST, without the query string; `/mcp` for a user MCP token
 * @property string $status MCP: success | error; REST: the HTTP status
 * @property string|null $error_message MCP only, truncated
 * @property int $duration_ms
 * @property string|null $ip
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class ApiActivityLog extends Model
{
    use Prunable;

    public const string KIND_MCP = 'mcp';

    public const string KIND_REST = 'rest';

    public const string TOKEN_MCP = 'mcp_token';

    public const string TOKEN_OAUTH = 'oauth_grant';

    public const string TOKEN_REST = 'rest_token';

    /** A token the panel issued to a user, REST or MCP. */
    public const string TOKEN_USER = 'user_token';

    /** An admin's key to the Admin Area API, REST or MCP. */
    public const string TOKEN_ADMIN = 'admin_token';

    /** The default of `api-logs.retention_days`. */
    public const int RETENTION_DAYS = 30;

    public const int PER_PAGE = 10;

    public const ?string UPDATED_AT = null;

    protected $fillable = [
        'kind',
        'token_type',
        'token_id',
        'token_name',
        'user_id',
        'admin_id',
        'actor_name',
        'actor_email',
        'engine_id',
        'project',
        'action',
        'method',
        'path',
        'status',
        'error_message',
        'duration_ms',
        'ip',
    ];

    protected function casts(): array
    {
        return [
            'token_id' => 'integer',
            'user_id' => 'integer',
            'admin_id' => 'integer',
            'engine_id' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::retentionDays()));
    }

    private static function retentionDays(): int
    {
        $days = Config::integer('api-logs.retention_days', self::RETENTION_DAYS);

        return $days > 0 ? $days : self::RETENTION_DAYS;
    }
}

<?php

namespace PanelAlpha\ClientArea\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A user's "Do not show again" on a project's access details popup
 * ({@see \PanelAlpha\ClientArea\Projects\AppCredentials::dismiss()}): the
 * Client Area no longer offers that user the popup on that project. The
 * login itself stays readable (the read route, the MCP tool, the Admin Area).
 *
 * @property int $id
 * @property int $user_id
 * @property int $application_id
 * @property Carbon|null $created_at
 */
class AppCredentialsDismissal extends Model
{
    public const ?string UPDATED_AT = null;

    protected $table = 'app_credentials_dismissals';

    protected $fillable = ['user_id', 'application_id'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'application_id' => 'integer',
        ];
    }
}

<?php

namespace PanelAlpha\ClientArea\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;

/**
 * A backup an Engine kept when the panel deleted its project
 * (`keep_backups`, {@see \PanelAlpha\ClientArea\Projects\KeptBackups}): the
 * Engine's kept backup on `engine_id`, and the panel's record of whose project
 * it was, so only that owner is offered it. The Engine keeps the backup until
 * its retention ends or someone deletes it; the record goes when the Engine's
 * kept list no longer holds it. A backup the Engine can no longer read is
 * marked, not dropped, and not offered: for good when it was sealed with an
 * APP_KEY changed since, else until that Engine's version changes.
 *
 * @property int $id
 * @property int $engine_id
 * @property int $engine_backup_id the Engine's backup id (`GET /backups/kept/{id}`)
 * @property string $project_username the deleted project's Engine name
 * @property string|null $domain the deleted project's main domain
 * @property int|null $user_id the project's owner; null in Community, whose one user owns every project
 * @property int|null $service_id the service the project belonged to
 * @property string|null $project_kind `container` or `php_hosting`
 * @property string|null $kind `manual` or `scheduled`
 * @property string|null $note
 * @property int|null $size_bytes
 * @property Carbon|null $backup_created_at
 * @property Carbon $project_deleted_at
 * @property Carbon|null $expires_at null: the Engine keeps it until it is deleted
 * @property string|null $restore_refused_code the Engine's code when it refused to restore it, unable to read it or finding it holds too little ({@see \PanelAlpha\ClientArea\Projects\KeptBackups::refuseRestore()})
 * @property string|null $restore_refused_engine_version the Engine version that refused it
 * @property array<string, mixed>|null $engine_data the Engine's kept backup as its list last answered it
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class KeptBackup extends Model
{
    protected $table = 'kept_backups';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'engine_id' => 'integer',
            'engine_backup_id' => 'integer',
            'user_id' => 'integer',
            'service_id' => 'integer',
            'size_bytes' => 'integer',
            'backup_created_at' => 'datetime',
            'project_deleted_at' => 'datetime',
            'expires_at' => 'datetime',
            'engine_data' => 'array',
        ];
    }

    public function engine(): EngineClient
    {
        return app(EngineResolver::class)->forEngine($this->engine_id);
    }
}

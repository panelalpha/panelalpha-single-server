<?php

namespace PanelAlpha\ClientArea\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What one Engine last answered about the backup key
 * ({@see \PanelAlpha\ClientArea\BackupKey\BackupKeys::sync()}), kept so the
 * settings page shows every Engine without calling it. Fingerprints only.
 *
 * @property int $id
 * @property int $engine_id
 * @property bool $supported whether the Engine lists the `backup_manifest_key` feature
 * @property string|null $fingerprint the fingerprint of the Engine's current key
 * @property Carbon|null $set_at when the Engine was first given its current key
 * @property list<string>|null $earlier the fingerprints of the earlier keys the Engine reads with
 * @property bool $unreadable the Engine cannot open its stored keys (its APP_KEY changed)
 * @property string|null $error_code why the last sync left it out of step: an Engine code, or `unreachable`
 * @property string|null $error
 * @property Carbon|null $checked_at when the Engine last answered
 * @property Carbon|null $synced_at when the Engine last held the panel's current key as its own
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class BackupKeyEngineState extends Model
{
    protected $table = 'backup_key_engine_states';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'engine_id' => 'integer',
            'supported' => 'boolean',
            'set_at' => 'datetime',
            'earlier' => 'array',
            'unreadable' => 'boolean',
            'checked_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }
}

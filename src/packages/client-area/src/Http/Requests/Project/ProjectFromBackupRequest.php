<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\VisibleName;

/**
 * POST /projects/from-backup – the old `InstanceInstallRequest` with
 * `install_type: backup`: the service the new project joins, the backup
 * (`backup_id` of the live project `instance_id`, as GET /backups/restorable
 * lists it), the domain and the site name. A deleted project's kept backup
 * is the administrator's to restore, so `instance_id` is required.
 */
final class ProjectFromBackupRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'service_id' => ['required', 'integer'],
            'instance_id' => ['required', 'integer', 'min:1'],
            'backup_id' => ['required', 'integer', 'min:1'],
            'domain' => ['nullable', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255', new VisibleName],
        ];
    }
}

<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Hosting\BackupService;
use PanelAlpha\ClientArea\Models\Application;

/**
 * PUT /projects/{application}/wordpress/backups/latest/restore – the one-click
 * "Restore Latest Backup". The panel picks the backup and what it restores;
 * `backupId` is the backup the caller confirmed (the Client Area's dialog
 * shows its date), refused when a newer one became the latest since, and
 * `confirm` is the restore route's own confirmation flag.
 *
 * `backupId` is required, so an empty or mistyped body never restores
 * whatever backup is newest. The by-id route's part flags are taken too; given,
 * they pick what is restored as they do there, and one of them must be true.
 * Without a backup to restore, the refusal says so whatever the body.
 */
final class RestoreLatestBackupRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'backupId' => ['required', 'integer'],
            'restoreDatabase' => ['nullable', 'boolean'],
            'restoreDirectory' => ['nullable', 'boolean'],
            'deleteExistingFiles' => ['nullable', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        $application = $this->route('application');
        if ($validator->errors()->has('backupId')
            && $application instanceof Application
            && app(BackupService::class)->latest($application)['data'] === null
        ) {
            throw ValidationException::withMessages([BackupService::NO_BACKUP_TO_RESTORE]);
        }

        parent::failedValidation($validator);
    }
}

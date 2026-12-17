<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * POST /projects/{application}/wordpress/backups – the old
 * `Requests/User/Instance/Wordpress/BackupRequest` rules. `backupType`
 * is the wp-cloud select the CA maps onto the two booleans; `retry_id` is
 * accepted for CA compatibility but the Engine has no retry endpoint (the
 * create always makes a new backup). `convert_from_id` converts an
 * incremental backup of a control-panel server to a full one; an Engine's
 * backups are all full, so there it makes a new backup.
 *
 * `note` is taken as `backupNote`: the backups the API answers name the field
 * `note`, so a client that sends back what it read would lose it otherwise.
 *
 * Both are at most 255 characters, the Engine's `note` limit, so the refusal
 * names the field the form sends.
 */
final class BackupStoreRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'backupDirectory' => ['nullable', 'boolean'],
            'backupDatabase' => ['nullable', 'boolean'],
            'backupType' => ['nullable', 'string', 'in:database,directory'],
            'backupNote' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:255'],
            // A backup has no name (the Engine keeps a note only): refused rather than silently dropped.
            'name' => ['prohibited'],
            'retry_id' => ['nullable', 'integer'],
            'convert_from_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.prohibited' => 'A backup has no name. Describe it in its note instead.'];
    }

    protected function prepareForValidation(): void
    {
        $type = Payload::nullableString($this->input('backupType'));

        if ($type === 'database') {
            $this->merge(['backupDirectory' => false, 'backupDatabase' => true]);
        } elseif ($type === 'directory') {
            $this->merge(['backupDirectory' => true, 'backupDatabase' => false]);
        }

        $note = Payload::nullableString($this->input('note'));
        if ($note !== null && Payload::nullableString($this->input('backupNote')) === null) {
            $this->merge(['backupNote' => $note]);
        }
    }
}

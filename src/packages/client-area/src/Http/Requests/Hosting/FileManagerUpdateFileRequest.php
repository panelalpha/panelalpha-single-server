<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /file-manager/update-file – the fm SPA FormData `{path (dirname), file, name, mtime?}`.
 */
final class FileManagerUpdateFileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'disk' => ['nullable', 'string'],
            'path' => ['nullable', 'string'],
            'name' => ['required', 'string'],
            'file' => ['required', 'file', 'max:'.FileManagerUploadRequest::maxKilobytes()],
            // The modification time of the file the editor opened (the listing's `timestamp`): a file changed since
            // is not saved over.
            'mtime' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['name.required' => 'The name of the file is required.', 'file.uploaded' => FileManagerUploadRequest::TEXT_NOT_STORED];
    }
}

<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /file-manager/zip – the fm SPA body `{disk, path, name, elements}`.
 */
final class FileManagerZipRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'disk' => ['nullable', 'string'],
            'path' => ['nullable', 'string'],
            'name' => ['required', 'string'],
            // `{directories: [...], files: [...]}` only: a list of `{type, path}` items names nothing to zip.
            'elements' => ['required', 'array:directories,files'],
            'elements.directories' => ['nullable', 'array'],
            'elements.directories.*' => ['string'],
            'elements.files' => ['nullable', 'array'],
            'elements.files.*' => ['string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // Laravel's `array:<keys>` failure reads "must be an array", which a
        // list of paths already is: name the shape the field takes.
        return [
            'elements.array' => 'The elements field must be an object with directories and files lists.',
        ];
    }
}

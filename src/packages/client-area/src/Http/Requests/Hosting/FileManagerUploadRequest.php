<?php

namespace PanelAlpha\ClientArea\Http\Requests\Hosting;

use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\Payload;

/**
 * POST /file-manager/upload – the fm SPA FormData `{disk, path, overwrite,
 * files[], names[]}`.
 */
final class FileManagerUploadRequest extends FormRequest
{
    /** PHP took the request but not the file: past its size limit, cut off, or no room for the temporary copy. */
    public const string TEXT_NOT_STORED = 'The server could not store the uploaded file, so nothing was saved: its disk may be full, or the file is too large. Try again later or contact your hosting provider.';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'disk' => ['nullable', 'string'],
            'path' => ['nullable', 'string'],
            'overwrite' => ['nullable'],
            'files' => ['required', 'array'],
            'files.*' => ['file', 'max:'.self::maxKilobytes()],
            'names' => ['nullable', 'array'],
            'names.*' => ['nullable', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['files.*.uploaded' => self::TEXT_NOT_STORED];
    }

    /** The largest file the file manager takes, in the kilobytes of the `max` rule. */
    public static function maxKilobytes(): int
    {
        return max(1, intdiv(Payload::int(config('client-area.upload_max_bytes', 268435456)) ?? 268435456, 1024));
    }
}

<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /projects/{application}/deploy/upload – the old RedeployUploadRequest.
 * The CA posts the raw request body with `?filename=&deploy_staging=`, so the
 * filename arrives as a query parameter.
 *
 * A name with a folder part (`a/b.zip`) or a bare `.zip` is refused with the
 * `/projects/upload-files` messages ({@see UploadFilesRequest}). The
 * other characters a browser's file name has (spaces, brackets, accents) stay
 * allowed: the CA sends the picked file's own name here.
 */
final class RedeployUploadRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'filename' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || preg_match('~[/\\\\\x00]~', $value) === 1 || $value === '.' || $value === '..') {
                        $fail('The filename field format is invalid.');

                        return;
                    }
                    if (pathinfo($value, PATHINFO_FILENAME) === '') {
                        $fail('The filename field must have a non-empty name.');
                    }
                },
            ],
            'deploy_staging' => ['sometimes', 'boolean'],
        ];
    }
}

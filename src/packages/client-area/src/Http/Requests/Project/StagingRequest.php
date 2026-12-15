<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /projects/{application}/staging – the old InstanceController::createStaging
 * rules. The domain is optional: the Engine allocates and
 * registers one for a copy of a site on panelalpha.online.
 *
 * `skip_uploads_dir` is refused when true: the Engine staging call has no way
 * to leave `wp-content/uploads` out and always copies the whole project, so the
 * flag would be ignored. False or a missing flag is fine.
 *
 * `protocol` and `dir` are the same: the Engine copy has neither (always the
 * root of its own domain, served as the Engine serves it), so `http://` and a
 * folder are refused. The values the copy does get (`https://`, no folder)
 * are accepted.
 */
final class StagingRequest extends FormRequest
{
    public const SKIP_UPLOADS_REFUSED = 'A staging copy always includes the uploads directory; skip_uploads_dir is not supported.';

    public const PROTOCOL_REFUSED = 'A staging copy is always created with https://; another protocol is not supported.';

    public const DIR_REFUSED = 'A staging copy is always created at the root of its domain; dir is not supported.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'protocol' => ['nullable', 'string', 'in:https://,http://', static function (string $attribute, mixed $value, Closure $fail): void {
                if ($value === 'http://') {
                    $fail(self::PROTOCOL_REFUSED);
                }
            }],
            'domain' => ['nullable', 'string', 'max:255', 'regex:/^(?!:\/\/)(?=.{1,229}$)((.{1,63}\.){1,127}(?![0-9]*$)[a-z0-9-]+\.?)$/i'],
            // A filled `dir` is refused; empty (null after the request's conversion) is fine.
            'dir' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]+$/', static function (string $attribute, mixed $value, Closure $fail): void {
                $fail(self::DIR_REFUSED);
            }],
            // Not `declined`: that rule is implicit and would refuse a request without the flag.
            'skip_uploads_dir' => ['nullable', 'boolean', static function (string $attribute, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                    $fail(self::SKIP_UPLOADS_REFUSED);
                }
            }],
        ];
    }
}

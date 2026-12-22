<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\WordPress;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Support\VisibleName;

/**
 * Site name – the CA sends `name` (old InstanceController::updateSiteName).
 */
final class SiteNameRequest extends FormRequest
{
    /**
     * A tag: `<` followed by a letter, `/`, `!` or `?`. The name is the
     * project's name and WordPress's `blogname`; pages escape it, but a tag
     * would show as raw markup in the browser tab and the project heading.
     * A lone `<` ("A < B", "<3") stays a name.
     */
    public const string MARKUP = '/<[a-z\/!?]/i';

    public const string MARKUP_REFUSAL = 'The site name cannot contain HTML tags.';

    /** A control character (NUL, a line break) is stored raw and breaks the site's RSS feed, which XML forbids it in. */
    public const string CONTROL = '/[\x00-\x1F\x7F]/';

    public const string CONTROL_REFUSAL = 'The site name cannot contain control characters such as a line break.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'not_regex:'.self::MARKUP, static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match(self::CONTROL, $value) === 1) {
                    $fail(self::CONTROL_REFUSAL);
                }
            }, new VisibleName],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.not_regex' => self::MARKUP_REFUSAL];
    }
}

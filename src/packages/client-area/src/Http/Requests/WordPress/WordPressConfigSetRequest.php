<?php

namespace PanelAlpha\ClientArea\Http\Requests\WordPress;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use PanelAlpha\ClientArea\Projects\ProjectSecrets;
use PanelAlpha\ClientArea\Support\WpConfigValue;

/**
 * PUT /projects/{application}/wordpress/config/{name} – the old
 * `ConfigController::update` rules (`value` and `type`, both required; the CA's
 * edit form always sends them, `ConfigActionsMixin.js:192-201`).
 */
final class WordPressConfigSetRequest extends FormRequest
{
    /** A secret's list value sent back unchanged would replace the secret with the mask and break the site. */
    public const MASK_REFUSAL = 'This is the mask the panel shows instead of the value. Enter the new value.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $name = $this->route('name');

        return [
            'value' => ['required', 'string', WpConfigValue::rule(), static function (string $attribute, mixed $value, Closure $fail) use ($name): void {
                if ($value === ProjectSecrets::MASK && is_string($name) && ProjectSecrets::isSecret($name)) {
                    $fail(self::MASK_REFUSAL);
                }
            }],
            'type' => ['required', 'string', 'in:constant,variable'],
        ];
    }
}

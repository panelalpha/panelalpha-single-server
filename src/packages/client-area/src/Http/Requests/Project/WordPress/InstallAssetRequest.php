<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project\WordPress;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Install a plugin or theme by its wordpress.org slug (the route's `{name}`),
 * optionally with `force` to reinstall over an existing copy.
 *
 * The CA sends no body (PluginsActionsMixin.js:38, ThemesActionsMixin.js:30);
 * the old route read none either. A `url` (an archive to install) is refused:
 * the Engine installs by slug only (`WpPluginInstallRequest`, `Plugins::install`
 * runs `wp plugin install <slug> [--force]`) and drops unknown fields, so a URL
 * passed on would silently install the latest release of the slug instead.
 * A `file` (an uploaded archive) is refused for the same reason.
 *
 * `activate` (plugins only) turns the plugin on once it is installed: the
 * General screen's one-click WooCommerce install sends it, so the shop works
 * without a second step.
 */
final class InstallAssetRequest extends FormRequest
{
    /**
     * The route's `{name}` is any string: one that cannot be a wordpress.org
     * slug is refused before anything is queued.
     */
    public const SLUG_REFUSAL = 'Use the plugin or theme name from wordpress.org: letters, digits, dots, dashes and underscores, at most 200 characters.';

    /** wordpress.org slugs (`wp plugin install <slug>`): no spaces, quotes or slashes. */
    public const SLUG_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,199}$/';

    public const URL_REFUSAL = 'Installing from a URL is not available on PanelAlpha Engine: a plugin or theme is installed by its wordpress.org name.';

    public const FILE_REFUSAL = 'Installing from a file is not available here: a plugin or theme is installed by its wordpress.org name.';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'url' => ['prohibited'],
            'file' => ['prohibited'],
            'force' => ['sometimes', 'boolean'],
            'activate' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $validator): void {
            $name = $this->route('name');
            if (! is_string($name) || preg_match(self::SLUG_PATTERN, $name) !== 1) {
                $validator->errors()->add('slug', self::SLUG_REFUSAL);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['url.prohibited' => self::URL_REFUSAL, 'file.prohibited' => self::FILE_REFUSAL];
    }
}

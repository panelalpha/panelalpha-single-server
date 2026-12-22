<?php

namespace PanelAlpha\ClientArea\Http\Requests\Project;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Onboarding\WordPressOrg;
use PanelAlpha\ClientArea\Projects\WordPressInstallService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\VisibleName;

/**
 * POST /projects/install – the old `InstanceInstallRequest` rules for
 * the body the CA sends (`OnboardingModalWrapper.vue:1605-1614`, the standard
 * form `OnboardingStandardFormModal.vue:713-730`). The template and the clone
 * are checked where they are used (`WordPressInstallService`, the edition's
 * `OnboardingTemplate`), so `instance_template_id` stays a plain integer; `dir`,
 * `db_prefix` and the admin password are checked where the Engine would refuse
 * them (a relative subdirectory, `WpConfigCreateRequest` `dbprefix`,
 * `WpCoreInstallRequest` `admin_password` min 8).
 */
final class InstallWordPressRequest extends FormRequest
{
    /** The install form's version select only offers these (`GET /projects/wordpress-versions`). */
    public const VERSION_NOT_OFFERED = 'This WordPress version is not available. Choose one of the versions the panel offers.';

    /**
     * This route installs WordPress and nothing else, so another project type
     * (`custom`, `compose`, ...) is refused.
     */
    public const TYPE_NOT_WORDPRESS = 'This request installs WordPress only. Other project types are created on the domain step or with a deploy.';

    public const LANGUAGE_NOT_OFFERED = 'This language is not available. Choose one of the languages the panel offers.';

    /**
     * The languages the install form offers (the CA's `STANDARD_LANGUAGES`,
     * frontend/client-area src/views/onboarding/standard-form.ts:15-19; the
     * paid plan's `user_locale` map gives the same codes), plus the other
     * names of English that `WordPressInstallService::locale()` reads as the
     * default (`en_US`, the old default `english`). Any other code would reach
     * `wp core download --locale` and leave a project with no WordPress.
     *
     * @var list<string>
     */
    public const OFFERED_LANGUAGES = [
        'en', 'ar', 'sq', 'bg_BG', 'ca', 'zh_CN', 'zh_TW', 'hr', 'cs_CZ', 'da_DK', 'nl_NL', 'fi', 'fr_FR', 'de_DE', 'el', 'he_IL', 'hu_HU',
        'id_ID', 'it_IT', 'ja', 'ko_KR', 'nb_NO', 'fa_IR', 'pl_PL', 'pt_PT', 'pt_BR', 'ro_RO', 'ru_RU', 'sl_SI', 'sk_SK', 'es_ES', 'sv_SE',
        'th', 'tr_TR', 'uk', 'vi', 'zh_HK',
        'en_US', 'english',
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'service_id' => ['required', 'integer'],
            'domain_id' => ['required', 'integer'],
            'type' => ['nullable', 'string', 'in:wordpress'],
            'install_method' => ['nullable', 'string', 'in:quick,standard,super_quick,simple,advanced'],
            'install_type' => ['nullable', 'string', 'in:clean,template,clone'],
            'instance_template_id' => ['nullable', 'integer'],
            'clone_instance_id' => ['nullable', 'integer'],
            'version' => [
                'nullable',
                'string',
                'regex:/^(latest|\d+\.\d+(\.\d+)?)$/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    // The Engine accepts any well-formed version and fails the
                    // install later ("Release not found"); the panel's own list
                    // is the catalogue, so refuse what it does not offer. An
                    // unreachable catalogue (an empty answer) refuses nothing.
                    if ($value === 'latest' || ! is_string($value)) {
                        return;
                    }
                    $offered = app(WordPressOrg::class)->availableVersions();
                    if ($offered !== [] && ! in_array($value, $offered, true)) {
                        $fail(self::VERSION_NOT_OFFERED);
                    }
                },
            ],
            'name' => ['nullable', 'string', 'max:255', new VisibleName],
            'protocol' => ['nullable', 'string', 'in:https://,http://'],
            // One folder under the document root: WP-CLI does not create
            // missing parent folders, so a deeper path fails at the Engine.
            'dir' => ['nullable', 'string', 'max:255', 'regex:/^(?!\.\.?$)[A-Za-z0-9._-]+$/'],
            'language' => ['nullable', 'string', 'max:32', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && $value !== '' && ! in_array($value, self::OFFERED_LANGUAGES, true)) {
                    $fail(self::LANGUAGE_NOT_OFFERED);
                }
            }],
            'db_name' => ['nullable', 'string'],
            'db_prefix' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_]+$/'],
            'admin_username' => ['nullable', 'string', 'max:60', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match(WordPressInstallService::TEMPLATE_ADMIN_USER, $value) !== 1) {
                    $fail(WordPressInstallService::TEMPLATE_ADMIN_USER_REFUSED);
                }
            }],
            'admin_email' => ['nullable', 'string', 'email', 'max:255', self::dottedEmailDomain()],
            'admin_password' => ['nullable', 'string', 'min:8'],
            'theme' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/'],
            'shared_access' => ['array'],
            'shared_access.*' => ['string', 'email'],
            'site_description' => ['nullable', 'string'],
        ];
    }

    /**
     * WordPress's `is_email()` refuses an address whose domain has no dot
     * (`a@b`), which Laravel's `email` rule takes: the queued install would
     * fail in WP-CLI after creating the site's database.
     */
    private static function dottedEmailDomain(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && str_contains($value, '@') && ! str_contains(trim(Str::afterLast($value, '@'), '.'), '.')) {
                $fail('validation.email')->translate();
            }
        };
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.in' => self::TYPE_NOT_WORDPRESS,
        ];
    }

    /**
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        $user = $this->user();
        if ($user instanceof Authenticatable) {
            app(WordPressInstallService::class)->recordRefusedForm($user, Payload::int($this->input('domain_id')), new ValidationException($validator));
        }

        parent::failedValidation($validator);
    }
}

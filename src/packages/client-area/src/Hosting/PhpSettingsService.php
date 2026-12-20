<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The PHP version and ini settings of one server account's domains.
 */
final class PhpSettingsService
{
    /**
     * A container (dind) project's PHP comes from its own image, so the Engine
     * refuses the domain PHP version/directives there; the panel answers the
     * same 422 first so the CA shows the reason.
     */
    public const PHP_HOSTING_VERSION_REFUSAL = 'The PHP version applies only to PHP hosting projects. A dind project runs PHP from its own image; set it there.';

    public const PHP_HOSTING_SETTINGS_REFUSAL = 'Custom PHP INI settings apply only to PHP hosting projects. A dind project runs PHP from its own image; set php.ini there.';

    /**
     * The four PHP settings the panel shows. The Engine keeps only the
     * directives a domain sets, not the values PHP runs with.
     *
     * @var list<string>
     */
    private const array SUGGESTED_PHP_DIRECTIVES = [
        'memory_limit',
        'upload_max_filesize',
        'post_max_size',
        'max_execution_time',
    ];

    public function __construct(
        private readonly PlanPhpVersions $phpVersions,
        private readonly ProjectDomains $projectDomains,
    ) {}

    /**
     * @return array{data: array<string, mixed>|string}
     */
    public function phpVersion(Application $application, string $domain): array
    {
        $domain = $this->assertDomainBelongsTo($application, $domain);

        return ['data' => (new DomainsApi($application->engine()))->phpVersion($application->engineProject(), $domain)];
    }

    public function setPhpVersion(Application $application, string $domain, string $version): void
    {
        $domain = $this->assertDomainBelongsTo($application, $domain);
        $this->assertPhpHosting($application, 'php_version', self::PHP_HOSTING_VERSION_REFUSAL);
        $this->phpVersions->assertPermitted($application, $version);

        try {
            (new DomainsApi($application->engine()))->setPhpVersion($application->engineProject(), $domain, ['version' => $version]);
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly() || ! $this->showsPhpVersion($application, $domain, $version)) {
                throw $e;
            }
        }
    }

    /**
     * The CA's PHP settings modal reads `directives` (a list of
     * `{directive, value}`), `configurable`, `custom_directives` and
     * `suggested_directives`. The Engine stores custom ini settings as a
     * directive => value map.
     *
     * @return array<string, mixed>
     */
    public function phpSettings(Application $application, string $domain): array
    {
        $domain = $this->assertDomainBelongsTo($application, $domain);
        $this->assertPhpHosting($application, 'project', self::PHP_HOSTING_SETTINGS_REFUSAL);

        $settings = (new DomainsApi($application->engine()))->phpDirectives($application->engineProject(), $domain);

        return [
            'configurable' => true,
            'custom_directives' => true,
            'directives' => self::presentedDirectives($settings),
            'suggested_directives' => array_map(
                static fn (string $directive): array => ['directive' => $directive, 'type' => 'text'],
                self::SUGGESTED_PHP_DIRECTIVES,
            ),
            'modifiable_directives_list' => true,
        ];
    }

    /**
     * @param  array<string, string|null>  $settings  directive => value
     */
    public function setPhpSettings(Application $application, string $domain, array $settings): void
    {
        $domain = $this->assertDomainBelongsTo($application, $domain);
        $this->assertPhpHosting($application, 'project', self::PHP_HOSTING_SETTINGS_REFUSAL);
        $settings = self::checkedSettings($settings);

        try {
            (new DomainsApi($application->engine()))->setPhpDirectives($application->engineProject(), $domain, ['settings' => $settings]);
        } catch (EngineValidationException $refusal) {
            throw $this->phpValueRefusal($refusal, $settings) ?? $refusal;
        }
    }

    /**
     * @return array{data: list<string>}
     */
    public function phpVersions(Application $application): array
    {
        return ['data' => $this->phpVersions->filter($application, (new DomainsApi($application->engine()))->availablePhpVersions())];
    }

    /**
     * The project's Engine name for the domain, or the old 422 when the domain
     * is not one of the project's.
     *
     * @throws ValidationException
     */
    private function assertDomainBelongsTo(Application $application, string $domain): string
    {
        $match = $this->projectDomains->find($application, $domain);
        if ($match === null) {
            throw ValidationException::withMessages(['domain' => ['Invalid domain.']]);
        }

        return Payload::string($match['domain'] ?? '');
    }

    /**
     * A container (dind) project runs PHP from its own image, so the Engine
     * refuses the domain PHP version/directives; refuse before any Engine call,
     * with the Engine's own field and text.
     *
     * @throws ValidationException
     */
    private function assertPhpHosting(Application $application, string $field, string $message): void
    {
        if ($application->isContainer()) {
            throw ValidationException::withMessages([$field => [$message]]);
        }
    }

    /**
     * Whether the Engine already answers $version for the domain. It stores the
     * version, then rebuilds the domain's PHP handler in the same call, so a
     * late answer for a version it already shows is a change made.
     */
    private function showsPhpVersion(Application $application, string $domain, string $version): bool
    {
        $lookup = new DomainsApi($application->engine()->withTimeout(ServerAccountService::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));

        return EngineLookups::first(
            static fn (): ?bool => $lookup->phpVersion($application->engineProject(), $domain) === $version ? true : null,
            ServerAccountService::ACCOUNT_LOOKUPS,
            ServerAccountService::ACCOUNT_LOOKUP_PAUSE_SECONDS,
        ) ?? false;
    }

    /**
     * The domain's directives as `{directive, value}` rows. The settings the
     * guide names are listed with an empty value until the domain sets them,
     * so the dialog offers them without a name to type.
     *
     * @param  array<string, mixed>  $settings  directive => value
     * @return list<array{directive: string, value: mixed}>
     */
    private static function presentedDirectives(array $settings): array
    {
        $directives = [];
        foreach (array_keys($settings) as $directive) {
            $directives[] = ['directive' => $directive, 'value' => $settings[$directive]];
        }

        foreach (self::SUGGESTED_PHP_DIRECTIVES as $directive) {
            if (! array_key_exists($directive, $settings)) {
                $directives[] = ['directive' => $directive, 'value' => ''];
            }
        }

        return $directives;
    }

    /**
     * The settings to send. A cleared one stays out of the map, which the
     * Engine replaces whole, so its file loses that directive.
     *
     * Whether a name is a directive is the Engine's to say: it checks it
     * against the domain's own PHP version (passed on by phpValueRefusal()).
     * The panel's own PHP lacks the extensions and older versions a domain
     * runs. Only a name that cannot be a directive at all keeps the key-0
     * `invalid_php_directive` text.
     *
     * @param  array<string, string|null>  $settings  directive => value
     * @return array<string, string|null>
     *
     * @throws ValidationException
     */
    private static function checkedSettings(array $settings): array
    {
        foreach ($settings as $directive => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', (string) $directive) !== 1) {
                throw ValidationException::withMessages(['Invalid PHP directive: '.$directive.'.']);
            }

            if (is_string($value) && preg_match("/[\n\x00]/", $value)) {
                throw ValidationException::withMessages(['settings' => ['Invalid directive value.']]);
            }

            if ($value === null || $value === '') {
                unset($settings[$directive]);
            }
        }

        return $settings;
    }

    /**
     * The Engine's refusal of a directive value names the customer's own value
     * and, for auto_prepend_file / auto_append_file, an example path as the
     * project's PHP sees it. Those trip the generic leak check, yet are no
     * Engine internals, so such a refusal is passed on as the Engine wrote it.
     *
     * @param  array<string, string|null>  $settings
     */
    private function phpValueRefusal(EngineValidationException $refusal, array $settings): ?ValidationException
    {
        $messages = [];
        foreach ($refusal->errors as $field => $fieldMessages) {
            $directive = str_starts_with((string) $field, 'settings.') ? substr((string) $field, strlen('settings.')) : null;
            if ($directive === null || ! array_key_exists($directive, $settings)) {
                return null;
            }

            foreach ($fieldMessages as $message) {
                if (! is_string($message)) {
                    return null;
                }
                $checked = str_replace('"'.(string) $settings[$directive].'"', '""', $message);
                $checked = (string) preg_replace('#/var/www/[^\s)"\']*#', '', $checked);
                if (EngineText::leaksInternals($checked)) {
                    return null;
                }
            }
            $messages[(string) $field] = array_values($fieldMessages);
        }

        return $messages === [] ? null : ValidationException::withMessages($messages);
    }
}

<?php

namespace PanelAlpha\ClientArea\Onboarding;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * Refuses a WordPress release the project's PHP cannot run before the install
 * starts ({@see WordPressPhpCompatibility}). A PHP version the Engine does not
 * tell refuses nothing: the install then goes on as before.
 */
final class WordPressVersionPhpGuard
{
    public const string TOO_OLD_FOR_PHP = 'WordPress %s does not run on PHP %s, the PHP version of this project. Choose WordPress %s or newer.';

    /**
     * @param  string|null  $version  null or `latest` for the newest release
     *
     * @throws ValidationException
     */
    public function assertRunsOnProjectPhp(Application $application, ?string $version): void
    {
        if ($version === null || $version === '' || $version === 'latest') {
            return;
        }

        $php = $this->projectPhp($application);
        if ($php !== null && ! WordPressPhpCompatibility::runsOn($version, $php)) {
            throw ValidationException::withMessages(['version' => [sprintf(
                self::TOO_OLD_FOR_PHP,
                $version,
                $php,
                WordPressPhpCompatibility::oldestWordPressFor($php),
            )]]);
        }
    }

    private function projectPhp(Application $application): ?string
    {
        try {
            $php = (new DomainsApi($application->engine()))->phpVersion($application->engineProject(), (string) $application->domain);
        } catch (EngineException|EngineValidationException $e) {
            report($e);

            return null;
        }

        return is_string($php) && $php !== '' ? $php : null;
    }
}

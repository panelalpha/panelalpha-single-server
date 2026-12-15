<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressApi;

/**
 * The wp-config constants that hold a credential: the database user and password
 * and the WordPress keys and salts. Their value never travels in a normal answer – the
 * config list and the installation details carry {@see MASK} instead – and is
 * read only through `POST /projects/{id}/secrets/reveal`, which confirms the
 * password and logs every request.
 */
final class ProjectSecrets
{
    /** The value a masked secret reads as, so the response keeps its key and type. */
    public const MASK = '********';

    /** The credentials WordPress itself defines; {@see ENGINE_MASKED} adds the rest. */
    private const NAMES = [
        'DB_USER',
        'DB_PASSWORD',
        'AUTH_KEY',
        'SECURE_AUTH_KEY',
        'LOGGED_IN_KEY',
        'NONCE_KEY',
        'AUTH_SALT',
        'SECURE_AUTH_SALT',
        'LOGGED_IN_SALT',
        'NONCE_SALT',
        'WP_CACHE_KEY_SALT',
    ];

    /**
     * What the Engine's `wp/config` routes answer masked (`value: null,
     * masked: true`): the database password and every name ending in `_KEY` or
     * `_SALT`, a constant the user added included
     * (Engine: core/app/System/Project/PhpHosting/WordPress/Config.php:73-76).
     * The panel masks and reveals them too, or such a constant could be written
     * but never read back.
     */
    private const ENGINE_MASKED = '/^(DB_PASSWORD|\w*_KEY|\w*_SALT)$/i';

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return self::NAMES;
    }

    public static function isSecret(?string $name): bool
    {
        return $name !== null && (in_array($name, self::NAMES, true) || preg_match(self::ENGINE_MASKED, $name) === 1);
    }

    /**
     * The real value of one wp-config constant, or null when the project has no
     * such constant.
     */
    public function reveal(Application $application, string $name): ?string
    {
        if (! self::isSecret($name)) {
            return null;
        }

        $api = new WordPressApi($application->engine(), $application->wordpressInstallPath());
        foreach (Payload::objects($api->config($application->engineProject())) as $row) {
            if (Payload::nullableString($row['name'] ?? null) !== $name) {
                continue;
            }
            // The Engine's config list leaves the database password and every
            // key and salt out (`masked`), so the value is read on its own.
            if (($row['masked'] ?? false) === true) {
                return $api->configValue($application->engineProject(), $name);
            }

            return Payload::nullableString($row['value'] ?? null);
        }

        return null;
    }
}

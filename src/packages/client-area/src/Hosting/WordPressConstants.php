<?php

namespace PanelAlpha\ClientArea\Hosting;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressApi;

/**
 * The string constants of a project's WordPress wp-config.php, read and set
 * through the Engine (`GET wp/config`, `PUT wp/config/{constant}`).
 */
final class WordPressConstants
{
    /**
     * One constant of the WordPress install's wp-config.php (one `GET wp/config`
     * list), or null when it has none.
     */
    public static function get(Application $application, string $constant): ?string
    {
        foreach (Payload::objects(self::api($application)->config($application->engineProject())) as $row) {
            if (Payload::nullableString($row['name'] ?? null) === $constant) {
                return Payload::nullableString($row['value'] ?? null);
            }
        }

        return null;
    }

    /**
     * Set one string constant of the WordPress install's wp-config.php
     * (`PUT wp/config/{constant}`, Engine `WpConfigSetRequest`).
     */
    public static function set(Application $application, string $constant, string $value): void
    {
        self::api($application)->setConfig($application->engineProject(), $constant, [
            'value' => $value,
            'type' => 'constant',
        ]);
    }

    /**
     * Set the WordPress install's `DB_NAME` to the renamed database.
     */
    public static function pointDatabaseAt(Application $application, string $database): void
    {
        self::set($application, 'DB_NAME', $database);
    }

    private static function api(Application $application): WordPressApi
    {
        return new WordPressApi($application->engine(), $application->wordpressInstallPath());
    }
}

<?php

namespace PanelAlpha\EngineClient;

use Illuminate\Support\Facades\Cache;
use PanelAlpha\EngineClient\Api\SystemApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\EngineClient\Support\Payload;

/**
 * What one Engine's API can do that an older one cannot (`GET system/info`
 * `features`, Engine 2.3.0 core/app/Lib/Host/ApiFeatures.php). An Engine without the
 * list has none of them. The same answer carries the Engine's `version`, which
 * decides a change the Engine lists no feature for ({@see self::versionAtLeast()}).
 *
 * The answer is cached per Engine connection (id and URL), so a panel that
 * talks to Engines of several versions decides per Engine, and an Engine
 * update is picked up within the TTL. A failed read is not cached, except an
 * Engine that could not be reached at all: that is remembered for
 * {@see self::UNREACHABLE_TTL_SECONDS}, so the checks of one page do not each
 * wait out the client timeout on a dead Engine.
 *
 * A failed read is answered with the last features that Engine listed (kept
 * for a week), so a `system/info` hiccup does not switch an Engine back to the
 * older calls. A successful read always overwrites it, so a downgrade is still
 * seen. An Engine never read successfully has no features.
 */
final class EngineFeatures
{
    /**
     * The typed `POST /projects` body with `source`, `PUT
     * /projects/{u}/source`, `/uploads`, `POST /vault/deploy-keys` and `source`
     * on a project read (Engine 2.3.0, `ApiFeatures::PROJECT_SOURCE`).
     */
    public const PROJECT_SOURCE = 'project_source';

    /**
     * `PUT /projects/{u}/source` takes a `project` source: an empty project is
     * filled with a copy of another (Engine 2.4.1, `ApiFeatures::PROJECT_SOURCE_ATTACH_COPY`).
     */
    public const PROJECT_SOURCE_ATTACH_COPY = 'project_source_attach_copy';

    /**
     * `PUT /projects/{u}/wp/auto-update` takes `plugin_items` and
     * `theme_items`, auto-updates for single plugins and themes by slug
     * (Engine 2.4.1, `ApiFeatures::WP_AUTO_UPDATE_ITEMS`).
     */
    public const WP_AUTO_UPDATE_ITEMS = 'wp_auto_update_items';

    /**
     * The Engine migrates WordPress sites with PanelAlpha Migrator 1.2.1 or
     * newer, which it installs on the source site itself. The panel does not
     * branch on it: its import is the wp-admin one on every Engine.
     */
    public const WORDPRESS_MIGRATION_DIRECTORY_PLUGIN = 'wordpress_migration_directory_plugin';

    /**
     * `POST /projects/{u}/backups/{id}/restore-into` takes the new project's
     * `limits` and `settings` (Engine 2.4.1, `ApiFeatures::BACKUP_RESTORE_INTO`).
     * An Engine without it may have the call and ignores them.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:30
     */
    public const BACKUP_RESTORE_INTO = 'backup_restore_into';

    /**
     * Restore-into takes a PHP hosting backup, WordPress included, and a
     * container backup holding databases besides its application database
     * (Engine 2.4.1, `ApiFeatures::BACKUP_RESTORE_INTO_CLASSIC`).
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:36
     */
    public const BACKUP_RESTORE_INTO_CLASSIC = 'backup_restore_into_classic';

    /**
     * `DELETE /projects/{u}` takes `keep_backups`, and `GET /backups/kept`,
     * `GET`/`DELETE /backups/kept/{id}` exist (Engine 2.4.1,
     * `ApiFeatures::BACKUP_KEEP_ON_DELETE`). Unscoped tokens only.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:42
     */
    public const BACKUP_KEEP_ON_DELETE = 'backup_keep_on_delete';

    /**
     * `POST /backups/kept/{id}/restore-into`: a new project made from a backup
     * a project delete kept, with the body and answer of the project's
     * restore-into (Engine 2.5.0).
     */
    public const KEPT_BACKUP_RESTORE_INTO = 'backup_kept_restore_into';

    /**
     * Named templates in a backup store (Engine 2.5.0): `POST
     * /projects/{u}/templates`, `GET /backup-containers/{c}/templates[/{name}]`,
     * `DELETE /backup-containers/{c}/templates/{name}`, and a `template`
     * source on `POST /projects` and `PUT /projects/{u}/source`. Unscoped
     * tokens only.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:52
     */
    public const BACKUP_TEMPLATES = 'backup_templates';

    /**
     * Project backups read from a backup store by their manifests, whichever
     * Engine wrote them (Engine 2.5.0): `GET
     * /backup-containers/{c}/stored-backups[/{project}/{backup}]`, and a
     * `backup` source on `POST /projects` and `PUT /projects/{u}/source`. So a
     * project is restored, or copied, onto another server than the one that
     * backed it up. Unscoped tokens only.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:59
     */
    public const BACKUP_SOURCE_STORED = 'backup_source_stored';

    /**
     * `POST` and `PUT /backup-containers` take `read_only`: the Engine only
     * reads such a store, and a write into it or a delete from it answers 409
     * `backup_container_read_only` (Engine 2.5.0). The one place that names the
     * flag and the field is {@see Api\BackupsApi::readOnlyFields()}.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:62
     */
    public const BACKUP_CONTAINER_READ_ONLY = 'backup_container_read_only';

    /**
     * `GET`/`PUT /system/backup-key` and `DELETE /system/backup-key/{fingerprint}`
     * (Engine 2.5.0): with a key set, the secret values of every backup and
     * template manifest the Engine writes are sealed with it, and a restore
     * from one sealed with a key the Engine does not hold answers 409
     * `backup_key_mismatch`. An Engine without the feature refuses a sealed
     * manifest (`manifest_schema_unsupported`). Unscoped tokens only. The
     * calls are in {@see Api\BackupKeyApi}.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:65
     */
    public const BACKUP_MANIFEST_KEY = 'backup_manifest_key';

    /**
     * `PUT /system/backup-key` takes `current`: with `false` the key is only
     * added to the earlier keys, for reading, and the Engine's current key
     * and what it seals with do not change at any moment
     * ({@see Api\BackupKeyApi::keep()}). An Engine without the feature
     * ignores the field and makes the key its current one, so `false` is sent
     * only where it is listed.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:68
     */
    public const BACKUP_KEY_READING_ONLY = 'backup_key_reading_only';

    /**
     * `/projects/{u}/pgsql/databases`, `users`, `privileges` and
     * `server-info`: PostgreSQL databases of a project, managed like its MySQL
     * ones (Engine 2.5.0). The feature says the routes exist, not that the
     * Engine's PostgreSQL server is on: it is off until the server's
     * administrator turns it on, and until then every call there is refused
     * with 409 `pgsql_not_enabled`. The panel does not manage them yet; what
     * the Engine refuses because of them is {@see Support\PgsqlRefusal}.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php:71, core/app/Http/Controllers/SystemController.php:61
     */
    public const PGSQL_DATABASES = 'pgsql_databases';

    /**
     * `/projects/{u}/ip-access` and its `rules`: a project's IP allow/deny
     * rules, enforced by the host proxy like the site password.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php
     */
    public const SITE_IP_ACCESS = 'site_ip_access';

    /**
     * `PUT /projects/{u}/password` takes `username`: Basic auth and the
     * password form then ask for it too. An older Engine ignores the field and
     * accepts any username, so it is sent only where the feature is listed.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php
     */
    public const SITE_PASSWORD_USERNAME = 'site_password_username';

    /**
     * `PUT /projects/{u}/file-logins/disable|enable`: the project's FTP and
     * SFTP logins off and on while its sites keep running (an archived
     * client), and a suspend turns them off too. An older Engine has neither,
     * so its FTP and SFTP accounts keep logging in.
     *
     * Engine: core/app/Lib/Host/ApiFeatures.php
     */
    public const PROJECT_FILE_LOGINS = 'project_file_logins';

    /**
     * The Engine release whose archive deploy takes `mode` (`replace` or
     * `overwrite`) on `POST /projects/{u}/deploy-archive` and on `POST
     * /projects/{u}/rebuild` with `zip_path`. It lists no feature for it, and an
     * older Engine ignores the field and always replaces `~/project` with the
     * archive, so the version decides.
     */
    public const string ARCHIVE_IMPORT_MODE_SINCE = '2.4.1';

    /**
     * The first Engine release whose core image has `ssh-keygen` and
     * `ssh-keyscan`: on an older one every SSH deploy key create fails.
     *
     * Engine: dockerfiles/Dockerfile-core (`openssh-client`, develop-2-5-4).
     */
    public const string DEPLOY_KEYS_SINCE = '2.5.4';

    private const TTL_SECONDS = 600;

    /**
     * How long the last answer an Engine gave outlives the TTL cache, so an
     * outage of any length keeps the calls the panel already made.
     */
    private const LAST_KNOWN_GOOD_TTL_SECONDS = 604800;

    /**
     * How long an Engine that could not be reached is not asked again: the
     * last known good answer stands in meanwhile, as for any failed read.
     */
    private const UNREACHABLE_TTL_SECONDS = 60;

    public static function supports(EngineClient $engine, string $feature): bool
    {
        return in_array($feature, self::of($engine), true);
    }

    /**
     * @return list<string>
     */
    public static function of(EngineClient $engine): array
    {
        return self::answer($engine)['features'];
    }

    /**
     * The release the Engine reports (`system/info` `version`, e.g. `2.4.1`);
     * null when it reports none or was never read successfully.
     */
    public static function version(EngineClient $engine): ?string
    {
        return self::answer($engine)['version'];
    }

    /**
     * Whether the Engine reports `$minimum` or a later release. An unknown or
     * unreadable version is an older Engine.
     */
    public static function versionAtLeast(EngineClient $engine, string $minimum): bool
    {
        $version = self::version($engine);
        if ($version === null || preg_match('/^v?(\d+\.\d+\.\d+)/', $version, $release) !== 1) {
            return false;
        }

        return version_compare($release[1], $minimum, '>=');
    }

    /**
     * @return array{features: list<string>, version: string|null}
     */
    private static function answer(EngineClient $engine): array
    {
        // A cached answer without `version`: read the Engine again rather than
        // call it an older one.
        $cached = Payload::object(Cache::get(self::key($engine)));
        if (array_key_exists('features', $cached) && array_key_exists('version', $cached)) {
            return self::decode($cached);
        }

        if (Cache::has(self::unreachableKey($engine))) {
            return self::lastKnownGood($engine);
        }
        // The last call to this Engine could not connect ({@see EngineHealth}): not asked again here, so a
        // page that checks every Engine does not wait out the client timeout per dead Engine.
        if (app(EngineHealth::class)->isDown($engine->connection()->id)) {
            return self::lastKnownGood($engine);
        }

        try {
            $info = (new SystemApi($engine))->info();
        } catch (EngineUnavailableException) {
            Cache::put(self::unreachableKey($engine), true, self::UNREACHABLE_TTL_SECONDS);

            return self::lastKnownGood($engine);
        } catch (EngineException|EngineValidationException) {
            return self::lastKnownGood($engine);
        }

        $answer = self::decode($info);
        self::rememberAnswer($engine, $answer);

        return $answer;
    }

    /**
     * Record the features and the version of a `system/info` the caller read anyway (the
     * host's scheduled refresh), so the next check does not read it again.
     *
     * @param  array<string, mixed>  $info  the `data` of `GET system/info`
     */
    public static function remember(EngineClient $engine, array $info): void
    {
        self::rememberAnswer($engine, self::decode($info));
    }

    /**
     * What the Engine last answered, for a read that failed: a week old is
     * still a better guess at its API than "an older Engine".
     *
     * @return array{features: list<string>, version: string|null}
     */
    private static function lastKnownGood(EngineClient $engine): array
    {
        return self::decode(Payload::object(Cache::get(self::lastKnownGoodKey($engine))));
    }

    /**
     * @param  array<string, mixed>  $answer  the `data` of `GET system/info`, or a cached answer
     * @return array{features: list<string>, version: string|null}
     */
    private static function decode(array $answer): array
    {
        $version = Payload::nullableString($answer['version'] ?? null);

        return [
            'features' => Payload::strings($answer['features'] ?? []),
            'version' => $version === '' ? null : $version,
        ];
    }

    /**
     * @param  array{features: list<string>, version: string|null}  $answer
     */
    private static function rememberAnswer(EngineClient $engine, array $answer): void
    {
        Cache::put(self::key($engine), $answer, self::TTL_SECONDS);
        Cache::put(self::lastKnownGoodKey($engine), $answer, self::LAST_KNOWN_GOOD_TTL_SECONDS);
        // An answer is proof the Engine is reachable again.
        Cache::forget(self::unreachableKey($engine));
    }

    private static function key(EngineClient $engine): string
    {
        return 'engine-client:features:'.self::connectionKey($engine);
    }

    private static function unreachableKey(EngineClient $engine): string
    {
        return 'engine-client:features-unreachable:'.self::connectionKey($engine);
    }

    private static function lastKnownGoodKey(EngineClient $engine): string
    {
        return 'engine-client:features-last-known-good:'.self::connectionKey($engine);
    }

    private static function connectionKey(EngineClient $engine): string
    {
        $connection = $engine->connection();

        return $connection->id.':'.md5($connection->url);
    }
}

<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Contracts\Auth\Authenticatable;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\AppCredentialsDismissal;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ProjectsApi;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;

/**
 * The login an app's recipe had the Engine generate (its `credentials:`, e.g.
 * an admin user and password the app is seeded with), as the Client Area and
 * the Admin Area show it under "Access details".
 *
 * The panel never keeps a value (no column, cache or log line): the mirror
 * keeps only the Engine's pointer ({@see pointer()}), and the values are read
 * from the Engine on each reveal ({@see reveal()}).
 *
 * "Do not show again" ({@see dismiss()}) is kept per user and project and only
 * stops the popup; the read stays open.
 *
 * Engine: core/app/Http/Resources/UserResource.php:62 -> appCredentials()
 * (`app_credentials: {available, fields: [{name, kind}], login_url, endpoint}`,
 * core/app/Lib/Deploy/Credentials/AppCredentials.php:370 -> pointer) and
 * core/app/Http/Controllers/User/AppCredentialsController.php:54 -> show
 * (`{data: {available, login_url, created_at, fields: [{name, kind, value}], note}}`,
 * AppCredentials.php:393 -> reveal). An Engine without them (no
 * `app_credentials` on the project, a 404 on the read) has no login to show.
 */
final class AppCredentials
{
    /** The field kinds the Engine declares. */
    public const array KINDS = ['username', 'email', 'password'];

    /** The activity entry of a reveal (the project's Logs tab). */
    public const string ACTION = 'user.instance.app_credentials.reveal';

    /** The activity entry of a "Do not show again" (the project's Logs tab). */
    public const string DISMISS_ACTION = 'user.instance.app_credentials.dismiss';

    /** The privilege a user the project is shared with needs; its owner needs none. */
    public const string PRIVILEGE = 'hosting.manage_env_file';

    /**
     * Whether the project has a generated login, where it is used and the
     * kinds of its fields, from the mirrored project: never a value, never an
     * Engine call, so a list carries it too.
     *
     * @return array{available: bool, login_url: string|null, fields: list<array{kind: string}>}
     */
    public static function pointer(Application $application): array
    {
        $pointer = Payload::object(Payload::object($application->engine_payload)['app_credentials'] ?? null);
        $fields = self::kinds($pointer['fields'] ?? null);

        if (($pointer['available'] ?? null) !== true || $fields === []) {
            return self::none();
        }

        return [
            'available' => true,
            'login_url' => self::url($pointer['login_url'] ?? null),
            'fields' => $fields,
        ];
    }

    /**
     * The values, read from the Engine now. A password the app may never have
     * taken is left out by the Engine, and `note` says what to use instead.
     *
     * @return array{available: bool, login_url: string|null, created_at: string|null, fields: list<array{kind: string, name: string, value: string}>, note: string|null}
     */
    public static function reveal(Application $application): array
    {
        try {
            $data = (new ProjectsApi($application->engine()))->appCredentials($application->engineProject());
        } catch (EngineRequestException $e) {
            // An Engine before app credentials has no such route.
            if ($e->engineStatus === 404) {
                return self::none() + ['created_at' => null, 'note' => null];
            }

            throw $e;
        }

        $fields = [];
        foreach (Payload::objects($data['fields'] ?? null) as $field) {
            $kind = Payload::string($field['kind'] ?? null);
            $value = $field['value'] ?? null;
            if (! in_array($kind, self::KINDS, true) || ! is_string($value)) {
                continue;
            }
            $fields[] = ['kind' => $kind, 'name' => Payload::string($field['name'] ?? null), 'value' => $value];
        }
        $note = Payload::nullableString($data['note'] ?? null);

        if (($data['available'] ?? null) !== true || ($fields === [] && $note === null)) {
            return self::none() + ['created_at' => null, 'note' => null];
        }

        return [
            'available' => true,
            'login_url' => self::url($data['login_url'] ?? null),
            'created_at' => Payload::nullableString($data['created_at'] ?? null),
            'fields' => $fields,
            'note' => $note,
        ];
    }

    /**
     * The user no longer wants the Client Area's popup on this project. Once
     * is enough: a second call changes nothing.
     */
    public static function dismiss(Application $application, Authenticatable $user): void
    {
        AppCredentialsDismissal::query()->firstOrCreate([
            'user_id' => $user->getAuthIdentifier(),
            'application_id' => $application->id,
        ]);
    }

    /**
     * Whether the user said "Do not show again" on this project.
     */
    public static function dismissed(Application $application, Authenticatable $user): bool
    {
        return AppCredentialsDismissal::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('application_id', $application->id)
            ->exists();
    }

    /**
     * The projects among `$applicationIds` the user said "Do not show again"
     * on, in one query (a project list).
     *
     * @param  list<int>  $applicationIds
     * @return array<int, true> application id => true
     */
    public static function dismissedAmong(array $applicationIds, Authenticatable $user): array
    {
        if ($applicationIds === []) {
            return [];
        }

        $dismissed = [];
        foreach (AppCredentialsDismissal::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('application_id', $applicationIds)
            ->pluck('application_id') as $value) {
            $id = Payload::int($value);
            if ($id !== null) {
                $dismissed[$id] = true;
            }
        }

        return $dismissed;
    }

    /**
     * @return array{available: false, login_url: null, fields: list<never>}
     */
    private static function none(): array
    {
        return ['available' => false, 'login_url' => null, 'fields' => []];
    }

    /**
     * @return list<array{kind: string}>
     */
    private static function kinds(mixed $fields): array
    {
        $kinds = [];
        foreach (Payload::objects($fields) as $field) {
            $kind = Payload::string($field['kind'] ?? null);
            if (in_array($kind, self::KINDS, true)) {
                $kinds[] = ['kind' => $kind];
            }
        }

        return $kinds;
    }

    /**
     * The login page, only as a web address: the Client Area opens it in a
     * new tab, so nothing else may pass as a link.
     */
    private static function url(mixed $value): ?string
    {
        $url = Payload::nullableString($value);
        if ($url === null || preg_match('#^https?://[^\s/?\#]+#i', $url) !== 1) {
            return null;
        }

        return $url;
    }
}

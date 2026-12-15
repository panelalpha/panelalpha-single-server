<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * The customer's WordPress administrator on a site copied from a template's
 * frozen copy. The copy carries the template's users only, so the panel gives
 * the install form's administrator to one of them with the Engine's WordPress
 * user calls (`wp/users`), by the rule the Engine itself applies to a site
 * restored from the template store:
 *
 *  1. a user with the e-mail gets the password and the administrator role;
 *  2. else a user with the login gets the e-mail, the password and the role;
 *  3. else a new administrator is created under the login.
 *
 * Only that user is touched and no login is renamed; the login that now holds
 * the password is returned for the Installation Details.
 */
final class TemplateAdministrator
{
    public const string ROLE = 'administrator';

    /**
     * @return string the WordPress login that now signs in with the password
     *
     * @throws EngineException
     * @throws EngineValidationException
     */
    public function claim(Application $application, string $login, string $email, string $password): string
    {
        $api = new WordPressApi($application->engine(), $application->wordpressInstallPath());
        $project = $application->engineProject();
        $users = $api->users($project);

        $byEmail = self::userWith($users, 'user_email', $email);
        if ($byEmail !== null) {
            $api->updateUser($project, $byEmail['id'], ['password' => $password, 'role' => self::ROLE, 'skip_plugins' => true]);

            return $byEmail['login'];
        }

        $byLogin = self::userWith($users, 'user_login', $login);
        if ($byLogin !== null) {
            $api->updateUser($project, $byLogin['id'], ['email' => $email, 'password' => $password, 'role' => self::ROLE, 'skip_plugins' => true]);

            return $byLogin['login'];
        }

        $created = $api->createUser($project, ['login' => $login, 'email' => $email, 'password' => $password, 'role' => self::ROLE, 'skip_plugins' => true]);
        $name = Payload::nullableString($created['user'] ?? null);

        return $name === null || $name === '' ? $login : $name;
    }

    /**
     * The user whose `$column` is `$value`, compared without case as WordPress
     * compares logins and e-mails; the lowest ID when several match.
     *
     * @param  list<array<string, mixed>>  $users  the Engine's `wp/users` rows
     * @return array{id: string, login: string}|null
     */
    private static function userWith(array $users, string $column, string $value): ?array
    {
        $found = null;
        foreach ($users as $user) {
            $id = Payload::int($user['ID'] ?? null);
            $login = Payload::nullableString($user['user_login'] ?? null);
            if ($id === null || $login === null || $login === '' || strcasecmp(Payload::string($user[$column] ?? ''), $value) !== 0) {
                continue;
            }
            if ($found === null || $id < $found['id']) {
                $found = ['id' => $id, 'login' => $login];
            }
        }

        return $found === null ? null : ['id' => (string) $found['id'], 'login' => $found['login']];
    }
}

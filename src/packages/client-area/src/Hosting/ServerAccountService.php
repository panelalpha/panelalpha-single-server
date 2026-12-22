<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\PrimaryDomainSwitcher;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceEmailUsage;
use PanelAlpha\ClientArea\Events\ProjectAccountCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainCreated;
use PanelAlpha\ClientArea\Events\ProjectDomainDeleted;
use PanelAlpha\EngineClient\Api\AccountsApi;
use PanelAlpha\EngineClient\Api\DomainsApi;
use PanelAlpha\EngineClient\Api\MysqlApi;
use PanelAlpha\EngineClient\Api\UsageApi;
use PanelAlpha\EngineClient\Api\WordPressApi;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineUnavailableException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;
use PanelAlpha\ClientArea\Http\Presenters\AccountPresenter;
use PanelAlpha\ClientArea\Http\Presenters\DomainPresenter;
use PanelAlpha\ClientArea\Http\Presenters\MysqlPresenter;
use PanelAlpha\ClientArea\Http\Presenters\UsagePresenter;
use PanelAlpha\ClientArea\Jobs\WordPress\PointWordPressAtRenamedDatabaseJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\AddonDomain;
use PanelAlpha\ClientArea\Support\DomainName;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PanelAlpha\ClientArea\Support\ProtectedProject;

/**
 * The hosting sections of one server account: databases, FTP, SFTP, domains
 * and usage. The CA's "server account" is the Engine project in
 * single-server mode, so the {application} route binding resolves it – this
 * service only orchestrates Engine calls and shaping.
 */
final class ServerAccountService
{
    public function __construct(
        private readonly MysqlPresenter $presenter,
        private readonly AccountPresenter $accounts,
        private readonly DomainPresenter $domains,
        private readonly UsagePresenter $usagePresenter,
        private readonly ApplicationRepository $applications,
        private readonly PrimaryDomainSwitcher $domainSwitcher,
        private readonly ServiceDirectory $services,
        private readonly ServiceEmailUsage $emailUsage,
        private readonly ServerAddress $serverAddress,
        private readonly ProjectDomains $projectDomains,
        private readonly AddedDomainGuard $addedDomains,
        private readonly SftpAccessTypes $sftpAccessTypes,
    ) {}

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{actions: array{rename: bool}}}
     */
    public function databases(Application $application): array
    {
        $databases = (new MysqlApi($application->engine()))->databases($application->engineProject());

        return [
            'data' => $this->presenter->databases($databases),
            // The Engine renames databases and the panel points a WordPress
            // install's DB_NAME at the new name; only a not-yet-detected project is refused.
            'meta' => ['actions' => ['rename' => $application->type !== null]],
        ];
    }

    public function createDatabase(Application $application, string $name): void
    {
        (new MysqlApi($application->engine()))->createDatabase($application->engineProject(), $name);
    }

    public function deleteDatabase(Application $application, string $name): void
    {
        (new MysqlApi($application->engine()))->deleteDatabase($application->engineProject(), $name);
    }

    /**
     * Rename one database. The Engine renames asynchronously (202 + task) and
     * the CA reloads the list right after the response, so the task is followed
     * here, as the old panel's synchronous rename behaved.
     *
     * The Engine does not rewrite wp-config.php, so a WordPress install's
     * DB_NAME is pointed at the new name once the rename completed (after the
     * request when it outlasts it, {@see PointWordPressAtRenamedDatabaseJob}).
     * Undetected projects fail closed: the rename must know whether a DB_NAME follows it.
     */
    public function renameDatabase(Application $application, string $name, string $newName): void
    {
        if ($application->type === null) {
            throw ValidationException::withMessages([self::DATABASE_RENAME_UNKNOWN_REFUSAL]);
        }

        // Read before the rename: afterwards a failed read could not tell
        // whether the install still needs its DB_NAME moved.
        $wordPressDatabase = $application->type === Application::TYPE_WORDPRESS
            ? $this->wordPressDatabaseName($application)
            : null;

        $engine = $application->engine();

        try {
            $response = (new MysqlApi($engine))->renameDatabase($application->engineProject(), $name, $newName);
        } catch (EngineRequestException $e) {
            // A project whose Engine create task is still running answers a busy
            // 409 that does not say it is still being prepared; keep the 409
            // (the old status) and give the CA the reason.
            if ($e->engineStatus === 409 && $application->status === 'pending') {
                throw new EngineRequestException(409, EngineText::STILL_PREPARING);
            }

            throw $e;
        }

        $taskId = Payload::int($response->json('data.id'));
        if ($taskId === null || $taskId <= 0) {
            // The Engine always answers 202 with a task; a 2xx without one is
            // malformed, so the rename is not proven.
            throw new EngineRequestException(200, 'The Engine did not return a task for the database rename.');
        }

        $completed = $this->waitForRenameTask($engine, $taskId);

        // The task carries the prefixed names (`DatabaseController::rename`).
        $details = Payload::object($response->json('data.details'));
        $from = Payload::nullableString($details['from'] ?? null);
        $to = Payload::nullableString($details['to'] ?? null);
        if ($wordPressDatabase === null || $from === null || $to === null || $wordPressDatabase !== $from) {
            return;
        }

        if (! $completed) {
            PointWordPressAtRenamedDatabaseJob::dispatch($application->id, $taskId, $to);

            return;
        }

        WordPressConstants::pointDatabaseAt($application, $to);
    }

    /**
     * The WordPress install's DB_NAME, or null when it has none. A wp-config.php
     * the Engine refuses to read (422) names no site database, as the Engine
     * treats it; a transport error or 5xx still stops the rename.
     */
    private function wordPressDatabaseName(Application $application): ?string
    {
        try {
            return WordPressConstants::get($application, 'DB_NAME');
        } catch (EngineValidationException) {
            return null;
        }
    }

    /**
     * Follow the Engine rename task so the CA's immediate reload sees the new
     * name. A connect/5xx hiccup or the wait budget only stops the wait (the
     * rename stays queued); a failed task answers the Engine message as a key-0 422.
     *
     * @return bool whether the task completed within the wait
     */
    private function waitForRenameTask(EngineClient $engine, int $taskId): bool
    {
        $deadline = now()->getTimestamp() + self::RENAME_WAIT_SECONDS;

        while (now()->getTimestamp() < $deadline) {
            try {
                $task = $engine->task($taskId);
            } catch (EngineUnavailableException|EngineRequestException $e) {
                // Best effort: the rename is queued Engine-side, so a poll hiccup
                // only stops the wait, it never fails the request.
                report($e);

                return false;
            }

            $status = Payload::string($task['status'] ?? '');
            if ($status === 'completed') {
                return true;
            }

            if (in_array($status, ['failed', 'cancelled'], true)) {
                throw ValidationException::withMessages([EngineTaskError::message($task) ?? self::DATABASE_RENAME_FAILED]);
            }

            Sleep::sleep(self::RENAME_POLL_SECONDS);
        }

        return false;
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function users(Application $application): array
    {
        $users = (new MysqlApi($application->engine()))->users($application->engineProject());

        return [
            'data' => $this->presenter->users($users),
            'meta' => [
                'require_database_to_create' => false,
                'privileges_supported' => true,
                // Engine users can be renamed; the CA shows the rename action.
                'rename_supported' => true,
            ],
        ];
    }

    public function createUser(Application $application, string $name, string $password): void
    {
        (new MysqlApi($application->engine()))->createUser($application->engineProject(), $name, $password);
    }

    /**
     * The Engine refuses to delete the database a WordPress site runs on, but
     * not the user it connects as; deleting that user takes the site down.
     */
    public const SITE_DATABASE_USER_REFUSAL = "The MySQL user ':user' is the one the project's WordPress connects as (DB_USER in wp-config.php) and cannot be deleted while the site uses it.";

    public function deleteUser(Application $application, string $name): void
    {
        // The route name may come with or without the account prefix (the
        // Engine adds it when missing), so compare after the same
        // normalisation updateUser() does.
        if ($application->type === Application::TYPE_WORDPRESS) {
            $siteUser = $this->wordPressDatabaseUser($application);
            $prefix = $application->mysqlPrefix();
            $qualified = $prefix !== '' && ! str_starts_with($name, $prefix) ? $prefix.$name : $name;
            if ($siteUser !== null && ($siteUser === $name || $siteUser === $qualified)) {
                throw ValidationException::withMessages([str_replace(':user', $siteUser, self::SITE_DATABASE_USER_REFUSAL)]);
            }
        }

        (new MysqlApi($application->engine()))->deleteUser($application->engineProject(), $name);
    }

    /**
     * The WordPress install's `DB_USER` (one `GET wp/config` list), or null when
     * it has none or wp-config.php cannot be read: a site whose config is
     * already broken does not hold its users back.
     */
    private function wordPressDatabaseUser(Application $application): ?string
    {
        try {
            $rows = Payload::objects((new WordPressApi($application->engine(), $application->wordpressInstallPath()))->config($application->engineProject()));
        } catch (EngineRequestException|EngineValidationException) {
            return null;
        }

        foreach ($rows as $row) {
            if (Payload::nullableString($row['name'] ?? null) === 'DB_USER') {
                return Payload::nullableString($row['value'] ?? null);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function updateUser(Application $application, string $name, array $params): void
    {
        $current = $this->qualifiedUserName($application, $name);
        $newName = self::filled($params['name'] ?? null);
        $desired = $newName === null ? $current : $this->qualifiedUserName($application, $newName);
        $password = self::filled($params['password'] ?? null);
        if ($desired === $current && $password === null) {
            // No Engine call would find out that the user does not exist.
            $this->assertUserExists($application, $current);

            return;
        }
        $siteUses = $this->siteConnectsAs($application, $current);

        if ($newName !== null && $desired !== $current) {
            $this->renameUserFollowingSite($application, $current, $newName, $desired, $siteUses);
        }
        if ($password !== null) {
            $this->changeUserPasswordFollowingSite($application, $desired, $password, $siteUses);
        }
    }

    /**
     * @throws EngineRequestException 404, as the Engine answers a rename of a user it does not have
     */
    private function assertUserExists(Application $application, string $name): void
    {
        $users = (new MysqlApi($application->engine()))->users($application->engineProject());
        if (! in_array($name, array_column($users, 'user'), true)) {
            throw new EngineRequestException(404, self::USER_NOT_FOUND);
        }
    }

    /**
     * The route names the user as the Engine stores it (prefixed), the CA body the new name without the prefix, and
     * a caller may spell either way: the Engine takes both and adds the prefix only when it is missing, so both names
     * are read the same way here.
     */
    private function qualifiedUserName(Application $application, string $name): string
    {
        $prefix = $application->mysqlPrefix();

        return $prefix !== '' && ! str_starts_with($name, $prefix) ? $prefix.$name : $name;
    }

    private static function filled(mixed $value): ?string
    {
        $value = Payload::nullableString($value);

        return $value !== null && $value !== '' ? $value : null;
    }

    /**
     * The Engine does not rewrite wp-config.php, so a renamed user or a new password of the user the WordPress site
     * connects as goes to DB_USER / DB_PASSWORD. Read before the change, as the database rename does.
     */
    private function siteConnectsAs(Application $application, string $user): bool
    {
        return $application->type === Application::TYPE_WORDPRESS && WordPressConstants::get($application, 'DB_USER') === $user;
    }

    /**
     * @param  string  $newName  as the caller sent it: the Engine qualifies it with the account prefix itself
     */
    private function renameUserFollowingSite(Application $application, string $current, string $newName, string $renamed, bool $siteUses): void
    {
        (new MysqlApi($application->engine()))->renameUser($application->engineProject(), $current, $newName);
        if ($siteUses) {
            WordPressConstants::set($application, 'DB_USER', $renamed);
        }
    }

    /**
     * The Engine looks the user up by its exact stored name, so after a rename this is the new one.
     */
    private function changeUserPasswordFollowingSite(Application $application, string $user, string $password, bool $siteUses): void
    {
        (new MysqlApi($application->engine()))->changeUserPassword($application->engineProject(), $user, $password);
        if ($siteUses) {
            WordPressConstants::set($application, 'DB_PASSWORD', $password);
        }
    }

    /**
     * @return array{data: array<string, mixed>|string}
     */
    public function privileges(Application $application, string $user, string $database): array
    {
        return ['data' => (new MysqlApi($application->engine()))->privileges($application->engineProject(), $user, $database)];
    }

    public function updatePrivileges(Application $application, string $user, string $database, string $privileges): void
    {
        $granted = array_map(static fn (string $privilege): string => strtoupper(trim($privilege)), explode(',', $privileges));
        if (! in_array('ALL PRIVILEGES', $granted, true)) {
            $this->refuseSiteDatabaseLogin($application, $user, $database);
        }

        (new MysqlApi($application->engine()))->updatePrivileges($application->engineProject(), $user, $database, $privileges);
    }

    public function revokePrivileges(Application $application, string $user, string $database): void
    {
        $this->refuseSiteDatabaseLogin($application, $user, $database);

        (new MysqlApi($application->engine()))->revokePrivileges($application->engineProject(), $user, $database);
    }

    public const string USER_NOT_FOUND = 'MySQL user not found.';

    /** The Engine takes nothing less for that grant: WordPress and its updates change the tables too. */
    public const SITE_DATABASE_PRIVILEGES_REFUSAL = "The MySQL user ':user' is the one the project's WordPress connects to ':database' as (DB_USER and DB_NAME in wp-config.php), so it keeps full privileges there while the site uses it.";

    /**
     * Refuses a privileges change of the user and database the WordPress site
     * connects with. A site whose wp-config.php cannot be read does not hold
     * them back, as for the user delete.
     */
    private function refuseSiteDatabaseLogin(Application $application, string $user, string $database): void
    {
        if ($application->type !== Application::TYPE_WORDPRESS) {
            return;
        }

        try {
            $rows = Payload::objects((new WordPressApi($application->engine(), $application->wordpressInstallPath()))->config($application->engineProject()));
        } catch (EngineRequestException|EngineValidationException) {
            return;
        }

        $config = [];
        foreach ($rows as $row) {
            $config[Payload::string($row['name'] ?? null)] = Payload::nullableString($row['value'] ?? null);
        }
        $siteUser = $config['DB_USER'] ?? null;
        $siteDatabase = $config['DB_NAME'] ?? null;
        if ($siteUser === null || $siteDatabase === null) {
            return;
        }

        // The Engine adds the account prefix to a name that lacks it.
        $prefix = $application->mysqlPrefix();
        $qualified = static fn (string $name): string => $prefix !== '' && ! str_starts_with($name, $prefix) ? $prefix.$name : $name;
        if (in_array($siteUser, [$user, $qualified($user)], true) && in_array($siteDatabase, [$database, $qualified($database)], true)) {
            throw ValidationException::withMessages([str_replace([':user', ':database'], [$siteUser, $siteDatabase], self::SITE_DATABASE_PRIVILEGES_REFUSAL)]);
        }
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function serverInfo(Application $application): array
    {
        // The Engine answers the users-DB host its own deploys pin for the
        // account, the only one the project's PHP can reach; its domain serves
        // HTTP on 443, never MySQL on 3306.
        return ['data' => (new MysqlApi($application->engine()))->serverInfo($application->engineProject())];
    }

    /**
     * @return array{data: array<string, mixed>}
     */
    public function phpmyadminSso(Application $application, ?int $databaseId = null): array
    {
        return ['data' => (new MysqlApi($application->engine()))->phpmyadminSsoToken($application->engineProject(), $databaseId)];
    }

    /** How long a delete of an FTP account holds and waits for its lock (an Engine delete takes seconds). */
    private const FTP_DELETE_LOCK_SECONDS = 60;

    /** A redirect would send the project's own URL away (see `updateDomain`). */
    public const MAIN_DOMAIN_REDIRECT = 'The main domain cannot be redirected: it is the address of the project. Redirect an addon domain instead, or make another domain the main one first.';

    // An undetected project fails closed on a database rename.
    public const DATABASE_RENAME_UNKNOWN_REFUSAL = 'The project kind is not known yet, so its database cannot be renamed.';

    public const DATABASE_RENAME_FAILED = 'The Engine could not rename the database.';

    /** Seconds between Engine task polls while a rename runs. */
    public const RENAME_POLL_SECONDS = 3;

    /**
     * Wall-clock budget for following a rename task. The rename stays queued
     * Engine-side when it runs out, so the request answers success.
     */
    public const RENAME_WAIT_SECONDS = 30;

    /**
     * @return array{data: list<array<string, mixed>>, meta: array{usage: bool}}
     */
    public function ftpAccounts(Application $application): array
    {
        return [
            'data' => $this->accounts->ftpList((new AccountsApi($application->engine()))->ftpAccounts($application->engineProject())),
            'meta' => ['usage' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  Authenticatable|null  $creator  the user who asked for it ({@see ProjectAccountCreated})
     * @return bool true once the account is there; false while the Engine is still creating it
     */
    public function createFtpAccount(Application $application, array $params, ?Authenticatable $creator = null): bool
    {
        // A missing domain means the project's main domain. It is filled before the lookup login below is built,
        // or a slow create would be searched as `user@` and report pending forever.
        if (Payload::string($params['domain'] ?? '') === '') {
            $params['domain'] = $this->mainDomain($application);
        }

        // The Engine names the account `{user}@{domain}` (FtpAccountController::store) and lists it under `user`.
        $login = Payload::string($params['user'] ?? '').'@'.Payload::string($params['domain'] ?? '');

        $created = $this->createAccount(
            static fn (AccountsApi $api) => $api->createFtpAccount($application->engineProject(), $params),
            static fn (AccountsApi $api): bool => in_array($login, array_column($api->ftpAccounts($application->engineProject()), 'user'), true),
            $application,
        );
        ProjectAccountCreated::dispatch($application, ProjectAccountCreated::FTP, $login, $creator);

        return $created;
    }

    /**
     * @throws ValidationException when the project has no main domain
     */
    private function mainDomain(Application $application): string
    {
        foreach ((new DomainsApi($application->engine()))->domains($application->engineProject()) as $domain) {
            if (($domain['type'] ?? null) === 'main' && Payload::string($domain['domain'] ?? '') !== '') {
                return Payload::string($domain['domain']);
            }
        }

        // The Add FTP Account dialog sends no domain when the project has one, so the `required` text would name a
        // field the user cannot see.
        throw ValidationException::withMessages(['domain' => [Payload::string(__('client-area::general.ftp_no_main_domain'))]]);
    }

    /**
     * An FTP or SFTP account create may take this long: the Engine adds it with
     * a docker exec, which waits while the host's Docker is busy (e.g. during a
     * backup's database dump). The create and the {@see ACCOUNT_LOOKUPS}
     * lookups stay under nginx's 60 s.
     */
    public const int ACCOUNT_CREATE_TIMEOUT_SECONDS = 40;

    /** How often a create that answered too slowly is looked for in the Engine's list. */
    public const int ACCOUNT_LOOKUPS = 3;

    public const int ACCOUNT_LOOKUP_TIMEOUT_SECONDS = 4;

    public const int ACCOUNT_LOOKUP_PAUSE_SECONDS = 2;

    public const string ACCOUNT_CREATE_PENDING = 'The server is still creating the account. It will appear in the list in a moment; if it does not, create it again.';

    /** The Engine's refusal of a new domain's name or alias that another domain holds. */
    public const string ENGINE_DOMAIN_EXISTS = 'Domain already exists.';

    /** The Engine's refusal of a taken alias on a domain update. */
    public const string ALIAS_NOT_AVAILABLE = 'Domain alias %s is not available';

    public const string DOMAIN_CREATE_PENDING = 'The server is still adding the domain. Reload the list in a minute: if the domain is not there, add it again.';

    public const string DOMAIN_DELETE_PENDING = 'The server is still removing the domain. Reload the list in a minute: if the domain is still there, delete it again.';

    /** The 409 of a delete while the same domain is still being added. */
    public const string DOMAIN_BEING_CREATED = 'The domain is still being added. Delete it once it is listed.';

    /** Above a create's longest run: the Engine call, then the lookups. */
    private const int DOMAIN_CREATE_LOCK_SECONDS = 180;

    /**
     * Runs $create. An Engine that took the call and answered too slowly may
     * still finish it, so the account is looked for: found means created, not
     * found yet means pending (a retry would only meet "User already exists.").
     * An Engine that never took the call still fails.
     *
     * @param  callable(AccountsApi): mixed  $create
     * @param  callable(AccountsApi): bool  $exists
     * @return bool true once the account is there; false while it is pending
     */
    private function createAccount(callable $create, callable $exists, Application $application): bool
    {
        try {
            $create(new AccountsApi($application->engine()->withTimeout(self::ACCOUNT_CREATE_TIMEOUT_SECONDS)));

            return true;
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }
        }

        $lookup = new AccountsApi($application->engine()->withTimeout(self::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));

        return self::lookFor(static fn (): ?bool => $exists($lookup) ? true : null) ?? false;
    }

    /**
     * The first answer of $look over the short lookups after a slow write.
     *
     * @template T
     *
     * @param  callable(): (T|null)  $look
     * @return T|null
     */
    private static function lookFor(callable $look): mixed
    {
        return EngineLookups::first($look, self::ACCOUNT_LOOKUPS, self::ACCOUNT_LOOKUP_PAUSE_SECONDS);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function updateFtpAccount(Application $application, string $user, array $params): void
    {
        // Waits for a running delete of the same account: the Engine answers
        // 500 for a login being removed, 404 once it is gone.
        Cache::lock(self::ftpDeleteLockKey($application->id, $user), self::FTP_DELETE_LOCK_SECONDS)
            ->block(self::FTP_DELETE_LOCK_SECONDS, static function () use ($application, $user, $params): void {
                (new AccountsApi($application->engine()))->updateFtpAccount($application->engineProject(), $user, $params);
            });
    }

    /**
     * One delete of an account at a time: the Engine answers 500 to parallel
     * deletes of the same account. A second one waits and then gets the
     * Engine's answer for an account that is gone.
     */
    public function deleteFtpAccount(Application $application, string $user): void
    {
        Cache::lock(self::ftpDeleteLockKey($application->id, $user), self::FTP_DELETE_LOCK_SECONDS)
            ->block(self::FTP_DELETE_LOCK_SECONDS, static function () use ($application, $user): void {
                (new AccountsApi($application->engine()))->deleteFtpAccount($application->engineProject(), $user);
            });
    }

    public static function ftpDeleteLockKey(int $applicationId, string $user): string
    {
        return 'user-application:ftp-delete:'.$applicationId.':'.strtolower($user);
    }

    /**
     * The FTP host/port shown in the account info modal: the server's IPv4
     * ({@see accountHost()}) and port 21 (the Engine reports no FTP port).
     *
     * @return array{data: array{host: string, port: int}}
     */
    public function ftpServerInfo(Application $application): array
    {
        return ['data' => ['host' => $this->accountHost($application), 'port' => 21]];
    }

    /**
     * The server's IPv4 for every domain, the project's domain only when no
     * address is known. FTP and SFTP do not pass the panelalpha.online proxy
     * or a CDN in front of a custom domain, so a name may not serve them.
     */
    private function accountHost(Application $application): string
    {
        return $this->serverAddress->ipv4($application) ?? (string) $application->domain;
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function sftpAccounts(Application $application): array
    {
        return [
            'data' => $this->accounts->sftpList((new AccountsApi($application->engine()))->sftpAccounts($application->engineProject())),
            'meta' => [
                'access_type' => $this->sftpAccessTypes->of($application),
                'actions' => ['edit_password'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  Authenticatable|null  $creator  the user who asked for it ({@see ProjectAccountCreated})
     * @return bool true once the account is there; false while the Engine is still creating it
     */
    public function createSftpAccount(Application $application, array $params, ?Authenticatable $creator = null): bool
    {
        $mapped = $this->sftpParams($application, $params, true);
        $login = Payload::string($mapped['username'] ?? '');

        $created = $this->createAccount(
            static fn (AccountsApi $api) => $api->createSftpAccount($application->engineProject(), $mapped),
            static fn (AccountsApi $api): bool => in_array($login, array_column($api->sftpAccounts($application->engineProject()), 'username'), true),
            $application,
        );
        ProjectAccountCreated::dispatch($application, ProjectAccountCreated::SFTP, $login, $creator);

        return $created;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function updateSftpAccount(Application $application, string $user, array $params): void
    {
        (new AccountsApi($application->engine()))->updateSftpAccount($application->engineProject(), $user, $this->sftpParams($application, $params, false));
    }

    /**
     * Map the CA's SFTP body to the Engine's: `type` → `auth_method`, and a
     * `{engine_username}_` prefix on a create username (the Engine's account
     * naming).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function sftpParams(Application $application, array $params, bool $create): array
    {
        $type = Payload::string($params['type'] ?? 'password');

        // Only the credential the chosen `type` uses.
        $mapped = [
            'auth_method' => $type,
            'password' => $type === 'password' ? ($params['password'] ?? null) : null,
            'public_key' => $type === 'public_key' ? ($params['public_key'] ?? null) : null,
        ];

        if ($create) {
            $username = Payload::string($params['username'] ?? '');
            $prefix = $application->engine_username.'_';
            $username = str_starts_with($username, $prefix) ? $username : $prefix.$username;

            // Engine max is 32; the `{engine_username}_` prefix counts.
            if (strlen($username) > 32) {
                throw ValidationException::withMessages(['username' => ['The username is too long for this project.']]);
            }

            $mapped['username'] = $username;
        }

        return array_filter($mapped, static fn ($v) => $v !== null);
    }

    public function deleteSftpAccount(Application $application, string $user): void
    {
        (new AccountsApi($application->engine()))->deleteSftpAccount($application->engineProject(), $user);
    }

    /**
     * End every open SFTP session through the Engine's
     * `sftp-accounts/kill-sessions`. The CA ignores the body.
     */
    public function disconnectAllSftpSessions(Application $application): void
    {
        (new AccountsApi($application->engine()))->killSftpSessions($application->engineProject());
    }

    /**
     * SFTP host/port: the host and port the server reports, else its IPv4
     * ({@see accountHost()}) and port 2222, which the Engine serves but does
     * not report ({@see ServerAddress::sftp()}).
     *
     * @return array{data: array{host: string, port: int}}
     */
    public function sftpServerInfo(Application $application): array
    {
        return ['data' => $this->serverAddress->sftp($application)];
    }

    /**
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function domains(Application $application): array
    {
        $domains = (new DomainsApi($application->engine()))->domains($application->engineProject());

        return [
            // A domain proxied to the project's app offers no document root.
            'data' => $this->domains->presentList($domains, (string) $application->id, app(ProxiedDomains::class)->of($application)),
            // DNS servers are disabled in single-server; the CA offers addon and
            // sub domains.
            'meta' => [
                'domain_types' => ['addon', 'sub'],
                'actions' => ['edit', 'delete'],
            ],
        ];
    }

    /**
     * Whether the Engine confirmed the new domain: false when its answer came
     * too late and its list shows the domain. The Engine adds the row before
     * writing the vhost and removes it when that fails, so a listed domain is
     * still being added. `no_ssl` only skips the certificate order: the Engine's
     * own `no_ssl` turns SSL off for good, so it is not sent.
     *
     * @param  array<string, mixed>  $params
     */
    public function createDomain(Application $application, array $params, Authenticatable $user): bool
    {
        $this->addedDomains->assertCreateAllowed($user, $application, $params);
        $orderSsl = ! filter_var($params['no_ssl'] ?? false, FILTER_VALIDATE_BOOLEAN);
        unset($params['no_ssl']);
        $params = $this->asOwnSubdomain($application, $params);
        $confirmed = $this->sendNewDomain($application, $params);
        if ($confirmed) {
            $this->projectDomains->recordHostNames($application);
            ProjectDomainCreated::dispatch($application, Payload::string($params['domain'] ?? null), Payload::string($params['type'] ?? null), $orderSsl);
        }

        return $confirmed;
    }

    /**
     * Holds the name's create lock, so a delete of the same name meanwhile
     * answers 409, not the Engine's "not found" for a domain listed a moment
     * later. A second create of the name goes on without the lock: the Engine
     * refuses it.
     *
     * @param  array<string, mixed>  $params
     */
    private function sendNewDomain(Application $application, array $params): bool
    {
        $name = DomainName::of(Payload::string($params['domain'] ?? null));
        $lock = self::domainCreateLock($application, $name);
        $held = self::tryToHold($lock);
        try {
            return $this->writeDomain(
                $application,
                static fn (DomainsApi $domains) => $domains->createDomain($application->engineProject(), AddonDomain::withWwwAlias($params)),
                static fn (array $listed): bool => self::listedDomain($listed, $name) !== null,
                listingConfirms: false,
            );
        } catch (EngineValidationException $e) {
            throw $this->takenAliasRefusal($e, $params) ?? $e;
        } finally {
            if ($held) {
                $lock->release();
            }
        }
    }

    private static function tryToHold(Lock $lock): bool
    {
        try {
            $lock->block(2);
        } catch (LockTimeoutException) {
            return false;
        }

        return true;
    }

    /**
     * The Engine refuses a new domain's taken alias with "Domain already
     * exists." under `aliases`, which reads as if the new domain were taken.
     * The refusal names the alias instead, in the words a domain update uses.
     * Null when none of the aliases is known to be in use.
     *
     * @param  array<string, mixed>  $params
     */
    private function takenAliasRefusal(EngineValidationException $e, array $params): ?ValidationException
    {
        if (! in_array(self::ENGINE_DOMAIN_EXISTS, $e->errors['aliases'] ?? [], true)) {
            return null;
        }

        $inUse = array_flip(array_map(static fn (string $known): string => DomainName::of($known), $this->applications->domainsInUse()));
        foreach (Payload::strings(AddonDomain::withWwwAlias($params)['aliases'] ?? null) as $alias) {
            $alias = DomainName::of($alias);
            if (isset($inUse[$alias])) {
                return ValidationException::withMessages(['aliases' => [sprintf(self::ALIAS_NOT_AVAILABLE, $alias)]]);
            }
        }

        return null;
    }

    /**
     * An addon domain below one of the project's own main or addon domains is
     * sent as that domain's subdomain, so it counts against the plan's
     * subdomain limit, not the addon limit. The closest such domain is its
     * parent; otherwise it is sent as it came.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function asOwnSubdomain(Application $application, array $params): array
    {
        if (($params['type'] ?? null) !== 'addon') {
            return $params;
        }

        try {
            $listed = (new DomainsApi($application->engine()))->domains($application->engineProject());
        } catch (EngineException) {
            return $params;
        }

        $name = DomainName::of(Payload::string($params['domain'] ?? null));
        $parent = null;
        foreach ($listed as $row) {
            $domain = DomainName::of(Payload::string($row['domain'] ?? null));
            if (in_array($row['type'] ?? null, ['main', 'addon'], true)
                && $domain !== ''
                && str_ends_with($name, '.'.$domain)
                && strlen($domain) > strlen($parent ?? '')) {
                $parent = $domain;
            }
        }

        return $parent === null ? $params : [...$params, 'type' => 'sub', 'parent_domain' => $parent];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function updateDomain(Application $application, string $domain, array $params, Authenticatable $user): void
    {
        $this->assertUpdateAllowed($user, $application, $domain, $params);

        $this->writeDomain(
            $application,
            static fn (DomainsApi $domains) => $domains->updateDomain($application->engineProject(), $domain, $params),
            static fn (array $listed): bool => self::showsUpdate(self::listedDomain($listed, $domain), $params),
        );
        $this->projectDomains->recordHostNames($application);
    }

    /**
     * The checks a domain update passes before the Engine is called: the plan's
     * aliases, a document root the project serves, and no redirect of the main
     * domain.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function assertUpdateAllowed(Authenticatable $user, Application $application, string $domain, array $params): void
    {
        $this->addedDomains->assertAliasesAllowed($user, $application, $params);
        if (array_key_exists('document_root', $params)) {
            app(ProxiedDomains::class)->assertDocumentRootServed($application, $domain, Payload::string($params['document_root']));
        }
        $this->refuseMainDomainRedirect($application, $domain, $params);
    }

    /**
     * A redirect of the main domain would send the project's own URL away.
     * Switching an old one off stays allowed. The Engine's own `type: main`
     * row counts too, in case the mirror names another domain.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function refuseMainDomainRedirect(Application $application, string $domain, array $params): void
    {
        $enablesRedirect = filter_var($params['redirect_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($enablesRedirect && (self::isMainDomain($application, $domain) || $this->isEngineMainDomain($application, $domain))) {
            throw ValidationException::withMessages(['redirect_enabled' => [self::MAIN_DOMAIN_REDIRECT]]);
        }
    }

    /**
     * Whether the Engine lists the domain as a `type: main` row of the project.
     */
    private function isEngineMainDomain(Application $application, string $domain): bool
    {
        $row = self::listedDomain((new DomainsApi($application->engine()))->domains($application->engineProject()), $domain);

        return ($row['type'] ?? null) === 'main';
    }

    /**
     * Whether the route's domain is the project's main domain, in any spelling
     * the Engine resolves to it ({@see domainKey()}).
     */
    private static function isMainDomain(Application $application, string $domain): bool
    {
        return self::domainKey($domain) === self::domainKey((string) $application->domain);
    }

    /**
     * A domain name as the Engine matches it: without case, and with or without
     * the trailing dot of a fully qualified name (`shop.example.com.`).
     */
    private static function domainKey(string $domain): string
    {
        return rtrim(DomainName::of($domain), '.');
    }

    /**
     * Whether the Engine confirmed the delete: false when it took the call,
     * answered too late, and its list still shows the domain (the delete is
     * still running and the Engine refuses a second one).
     */
    public function deleteDomain(Application $application, string $domain): bool
    {
        // The CA hides delete for the main domain; refuse it here without an
        // Engine call, with the old panel's message. The Engine refuses only its
        // own main domain, so this guard stays first.
        if (self::isMainDomain($application, $domain)) {
            // Under the `domain` field, as the Engine answers it.
            throw ValidationException::withMessages(['domain' => ['Cannot delete main domain']]);
        }

        self::refuseWhileCreating($application, $domain);
        try {
            $confirmed = $this->writeDomain(
                $application,
                static fn (DomainsApi $domains) => $domains->deleteDomain($application->engineProject(), $domain),
                static fn (array $listed): bool => self::listedDomain($listed, $domain) === null,
                pendingWhenUnconfirmed: true,
            );
        } catch (EngineRequestException $e) {
            // The create may have started while the Engine looked: its row
            // is not there yet, the domain will be.
            if ($e->engineStatus === 404) {
                self::refuseWhileCreating($application, $domain);
            }

            throw $e;
        }
        // The DNS and e-mail hooks wait for a delete the Engine confirmed.
        if ($confirmed) {
            $this->projectDomains->recordHostNames($application);
            ProjectDomainDeleted::dispatch($application, $domain, '');
        }

        return $confirmed;
    }

    /**
     * Held by a domain create from before its Engine call until the answer.
     */
    public static function domainCreateLock(Application $application, string $domain): Lock
    {
        return Cache::lock('client-area:domain-create:'.$application->id.':'.sha1(DomainName::of($domain)), self::DOMAIN_CREATE_LOCK_SECONDS);
    }

    /**
     * @throws EngineRequestException 409 while a create of the domain runs
     */
    private static function refuseWhileCreating(Application $application, string $domain): void
    {
        $probe = self::domainCreateLock($application, $domain);
        if (! $probe->get()) {
            throw new EngineRequestException(409, self::DOMAIN_BEING_CREATED);
        }
        $probe->release();
    }

    /**
     * Runs a domain create, update or delete. The Engine applies it with a
     * webserver rebuild that can wait behind other projects' rebuilds, so the
     * call may time out while the change still completes. When the Engine took
     * the call and answered too slowly, its domain list is read again: a change
     * it shows has succeeded, one it does not keeps the timeout answer. The
     * lookups stay under nginx's 60 s.
     *
     * A create listed by the Engine is still under way (`$listingConfirms`
     * false), since the Engine drops the row when the vhost fails. A delete
     * still listed is under way too (`$pendingWhenUnconfirmed`).
     *
     * @param  callable(DomainsApi): mixed  $write
     * @param  callable(list<array<string, mixed>>): bool  $applied  the Engine's domain list shows the change
     * @return bool true when the Engine confirmed the change, false when it is still under way
     */
    private function writeDomain(Application $application, callable $write, callable $applied, bool $listingConfirms = true, bool $pendingWhenUnconfirmed = false): bool
    {
        try {
            $write(new DomainsApi($application->engine()));

            return true;
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }
            $slow = $e;
        }

        $lookup = new DomainsApi($application->engine()->withTimeout(self::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));
        if (self::lookFor(static fn (): ?bool => $applied($lookup->domains($application->engineProject())) ? true : null)) {
            return $listingConfirms;
        }

        if ($pendingWhenUnconfirmed) {
            return false;
        }

        throw $slow;
    }

    /**
     * The Engine's row of a domain (names compare as {@see domainKey()}), or null.
     *
     * @param  list<array<string, mixed>>  $listed
     * @return array<string, mixed>|null
     */
    private static function listedDomain(array $listed, string $domain): ?array
    {
        $key = self::domainKey($domain);
        foreach ($listed as $row) {
            if (self::domainKey(Payload::string($row['domain'] ?? null)) === $key) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether the Engine's row already holds every value an update sent; a
     * key the row does not show counts as not applied.
     *
     * @param  array<string, mixed>|null  $row
     * @param  array<string, mixed>  $params
     */
    private static function showsUpdate(?array $row, array $params): bool
    {
        if ($row === null) {
            return false;
        }
        $details = Payload::object($row['details'] ?? null) + $row;
        foreach ($params as $key => $sent) {
            if (! array_key_exists($key, $details)) {
                return false;
            }
            $shown = $details[$key];
            if (is_array($sent) || is_array($shown)) {
                $set = static function (mixed $list): array {
                    $names = array_map(static fn (string $name): string => DomainName::of($name), Payload::strings($list));
                    $names = array_values(array_unique($names));
                    sort($names);

                    return $names;
                };
                if ($set($sent) !== $set($shown)) {
                    return false;
                }
            } elseif (is_bool($sent) || is_bool($shown)) {
                if (filter_var($sent, FILTER_VALIDATE_BOOLEAN) !== filter_var($shown, FILTER_VALIDATE_BOOLEAN)) {
                    return false;
                }
            } elseif (trim((string) (is_scalar($sent) ? $sent : '')) !== trim((string) (is_scalar($shown) ? $shown : ''))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Make an addon domain the project's primary domain through the
     * `PrimaryDomainSwitcher`.
     */
    public function setAsPrimaryDomain(Application $application, string $domain): void
    {
        // A container project is redeployed by the switch, which a protected project refuses.
        ProtectedProject::refuse($application->engineProject());

        $this->domainSwitcher->switch($application, DomainName::of($domain));
    }

    public function setSslSettings(Application $application, string $domain, bool $forceHttps): void
    {
        // A domain that is not the project's answers 404 before any Engine write.
        $match = $this->projectDomains->find($application, $domain);
        if ($match === null) {
            abort(404);
        }

        // A write the Engine took but answered too slowly is judged by its
        // domain list, as the other domain writes are.
        $name = Payload::string($match['domain'] ?? '');
        $params = ['force_https_redirect' => $forceHttps];
        $this->writeDomain(
            $application,
            static fn (DomainsApi $domains) => $domains->updateDomain($application->engineProject(), $name, $params),
            static fn (array $listed): bool => self::showsUpdate(self::listedDomain($listed, $name), $params),
        );
    }

    /**
     * @return array{data: array<string, mixed>, supported_metrics: array<string, bool>}
     */
    public function usage(Application $application): array
    {
        return $this->usagePresenter->present(
            (new UsageApi($application->engine()))->usage($application->engineProject()),
            $this->emailUsage->usage($this->services->ofApplication($application)),
        );
    }
}

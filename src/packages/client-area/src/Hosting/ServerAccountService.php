<?php

namespace PanelAlpha\ClientArea\Hosting;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\Response;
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
use PanelAlpha\ClientArea\Events\SslCertificateInstalled;
use PanelAlpha\EngineClient\Api\AccountsApi;
use PanelAlpha\EngineClient\Api\ContainersApi;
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
use PanelAlpha\ClientArea\Http\Presenters\SslCertificatePresenter;
use PanelAlpha\ClientArea\Http\Presenters\UsagePresenter;
use PanelAlpha\ClientArea\Jobs\Application\WatchSslOrderJob;
use PanelAlpha\ClientArea\Jobs\WordPress\PointWordPressAtRenamedDatabaseJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\PlanDomainGuard;
use PanelAlpha\ClientArea\Provisioning\ProvisionWaiter;
use PanelAlpha\ClientArea\Support\AddonDomain;
use PanelAlpha\ClientArea\Support\EngineText;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Tasks\EngineTaskError;
use PanelAlpha\ClientArea\Support\ProtectedProject;
use Throwable;

/**
 * The hosting sections of one server account: databases, FTP, SFTP, cron,
 * domains, SSL and PHP. The CA's "server account" is the Engine project in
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
        private readonly SslCertificatePresenter $certificates,
        private readonly ApplicationRepository $applications,
        private readonly PrimaryDomainSwitcher $domainSwitcher,
        private readonly PlanPhpVersions $phpVersions,
        private readonly ServiceDirectory $services,
        private readonly ServiceEmailUsage $emailUsage,
        private readonly ServerAddress $serverAddress,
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

        self::pointWordPressAt($application, $to);
    }

    /**
     * Set the WordPress install's `DB_NAME` to the renamed database (a string
     * constant, `PUT wp/config/{constant}`, Engine `WpConfigSetRequest`).
     */
    public static function pointWordPressAt(Application $application, string $database): void
    {
        self::setWordPressConstant($application, 'DB_NAME', $database);
    }

    /**
     * Set one string constant of the WordPress install's wp-config.php
     * (`PUT wp/config/{constant}`, Engine `WpConfigSetRequest`).
     */
    public static function setWordPressConstant(Application $application, string $constant, string $value): void
    {
        (new WordPressApi($application->engine(), $application->wordpressInstallPath()))->setConfig($application->engineProject(), $constant, [
            'value' => $value,
            'type' => 'constant',
        ]);
    }

    /**
     * The WordPress install's DB_NAME, or null when it has none. A wp-config.php
     * the Engine refuses to read (422) names no site database, as the Engine
     * treats it; a transport error or 5xx still stops the rename.
     */
    private function wordPressDatabaseName(Application $application): ?string
    {
        try {
            return self::wordPressConstant($application, 'DB_NAME');
        } catch (EngineValidationException) {
            return null;
        }
    }

    /**
     * One constant of the WordPress install's wp-config.php (one `GET wp/config`
     * list), or null when it has none.
     */
    public static function wordPressConstant(Application $application, string $constant): ?string
    {
        foreach (Payload::objects((new WordPressApi($application->engine(), $application->wordpressInstallPath()))->config($application->engineProject())) as $row) {
            if (Payload::nullableString($row['name'] ?? null) === $constant) {
                return Payload::nullableString($row['value'] ?? null);
            }
        }

        return null;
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
        $api = new MysqlApi($application->engine());

        // The route name is the Engine's stored (prefixed) name and the CA body
        // carries the unprefixed one; normalise both through the account prefix,
        // or an unchanged name renames to itself. The Engine takes the route
        // name either way, so both spellings are the same user.
        $prefix = $application->mysqlPrefix();
        $current = $prefix !== '' && ! str_starts_with($name, $prefix) ? $prefix.$name : $name;

        $unprefixed = Payload::nullableString($params['name'] ?? null);
        $desired = $unprefixed !== null && $unprefixed !== '' ? $prefix.$unprefixed : $current;
        $password = Payload::nullableString($params['password'] ?? null);
        $password = $password !== null && $password !== '' ? $password : null;

        // The Engine does not rewrite wp-config.php, so a renamed user or new
        // password must be written to DB_USER / DB_PASSWORD. Read before the
        // change, as the database rename does.
        $siteUser = ($desired !== $current || $password !== null) && $application->type === Application::TYPE_WORDPRESS
            ? self::wordPressConstant($application, 'DB_USER')
            : null;

        if ($desired !== $current) {
            $api->renameUser($application->engineProject(), $current, $unprefixed ?? '');
            if ($siteUser === $current) {
                self::setWordPressConstant($application, 'DB_USER', $desired);
                $siteUser = $desired;
            }
            $current = $desired;
        }

        if ($password !== null) {
            // The Engine looks the user up by its exact stored name, so the
            // password change must target the post-rename name.
            $api->changeUserPassword($application->engineProject(), $current, $password);
            if ($siteUser === $current) {
                self::setWordPressConstant($application, 'DB_PASSWORD', $password);
            }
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
        if (! in_array('ALL PRIVILEGES', $granted, true) && array_diff(self::SITE_DATABASE_PRIVILEGES, $granted) !== []) {
            $this->refuseSiteDatabaseLogin($application, $user, $database);
        }

        (new MysqlApi($application->engine()))->updatePrivileges($application->engineProject(), $user, $database, $privileges);
    }

    public function revokePrivileges(Application $application, string $user, string $database): void
    {
        $this->refuseSiteDatabaseLogin($application, $user, $database);

        (new MysqlApi($application->engine()))->revokePrivileges($application->engineProject(), $user, $database);
    }

    /** What WordPress needs on its own database to serve and save pages. */
    public const SITE_DATABASE_PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    public const SITE_DATABASE_PRIVILEGES_REFUSAL = "The MySQL user ':user' is the one the project's WordPress connects to ':database' as (DB_USER and DB_NAME in wp-config.php), so it keeps at least SELECT, INSERT, UPDATE and DELETE there while the site uses it.";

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

    /**
     * The Engine has no per-account SFTP access type, so the CA action answers
     * a key-0 422 instead of an HTML/405.
     */
    public const SFTP_ACCESS_TYPE_REFUSAL = 'Changing the SFTP account access type is not available until the Engine adds a dedicated endpoint.';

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
        for ($look = 1; $look <= self::ACCOUNT_LOOKUPS; $look++) {
            try {
                if ($exists($lookup)) {
                    return true;
                }
            } catch (EngineException) {
                // As busy as the create was: the next look may get through.
            }
            if ($look < self::ACCOUNT_LOOKUPS) {
                Sleep::sleep(self::ACCOUNT_LOOKUP_PAUSE_SECONDS);
            }
        }

        return false;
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
                // The Engine has no per-account access type; accounts are always
                // SFTP-only.
                'access_type' => 'sftp',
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
     * The Engine has no per-account access type, so refuse. The request still
     * validates `access_type` first, as the old panel did.
     */
    public function setSftpAccessType(Application $application, string $accessType): void
    {
        throw ValidationException::withMessages([self::SFTP_ACCESS_TYPE_REFUSAL]);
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
     * Prefix of the per-project lock every cron create, update and delete
     * holds (+ the project id). An older Engine rewrites the whole crontab
     * per change without a lock, so parallel writes dropped each other's jobs.
     */
    public const string CRON_WRITE_LOCK = 'client-area:crontab:';

    /** Longer than a change holding it: the Engine call plus the list looks after a slow answer. */
    private const int CRON_WRITE_LOCK_SECONDS = 120;

    /** How long a change waits for the one before it, within the request's time. */
    private const int CRON_WRITE_WAIT_SECONDS = 30;

    public const string CRON_WRITE_BUSY = 'Another change of this project\'s cron jobs is still being saved. Try again in a moment.';

    /**
     * Runs one change of the project's crontab while no other runs.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function cronWrite(Application $application, callable $change): mixed
    {
        try {
            return Cache::lock(self::CRON_WRITE_LOCK.$application->id, self::CRON_WRITE_LOCK_SECONDS)
                ->block(self::CRON_WRITE_WAIT_SECONDS, $change);
        } catch (LockTimeoutException) {
            abort(409, self::CRON_WRITE_BUSY);
        }
    }

    /**
     * `meta.services`: the Compose services a container project's job
     * can run in, which the Add/Edit dialog offers; null on PHP hosting, whose
     * jobs name no service.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{services: list<string>|null}}
     */
    public function cronJobs(Application $application): array
    {
        return [
            'data' => $this->accounts->cronList((new AccountsApi($application->engine()))->cronJobs($application->engineProject())),
            'meta' => ['services' => $application->isContainer() ? $this->composeServices($application) : null],
        ];
    }

    /**
     * The services of the project's containers (`GET E:/containers`), once
     * each, in the Engine's order. A project not deployed yet has none, and a
     * failed read leaves the list empty instead of failing the cron page.
     *
     * @return list<string>
     */
    private function composeServices(Application $application): array
    {
        try {
            $containers = (new ContainersApi($application->engine()))->list($application->engineProject());
        } catch (EngineRequestException|EngineUnavailableException) {
            return [];
        }

        $services = [];
        foreach ($containers as $container) {
            $service = $container['service'];
            if ($service !== '' && ! in_array($service, $services, true)) {
                $services[] = $service;
            }
        }

        return $services;
    }

    /**
     * The new job as the list shows it (the Engine's `CronJobResource`), so a
     * client has its `hash` without listing again; null when the Engine
     * answers no job.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    public function createCronJob(Application $application, array $params): ?array
    {
        $params = $this->cronParams($params);

        return $this->cronWrite($application, fn (): ?array => $this->createCronJobNow($application, $params));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function createCronJobNow(Application $application, array $params): ?array
    {
        try {
            return $this->presentedCronJob((new AccountsApi($application->engine()))->createCronJob($application->engineProject(), $params));
        } catch (EngineUnavailableException $e) {
            // The Engine writes one crontab change at a time and a waiting one
            // may finish after the call timeout. A job the list shows succeeded;
            // one it does not show keeps the timeout answer.
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }

            return $this->listedCronJob($application, $params) ?? throw $e;
        } catch (EngineRequestException $e) {
            if (! self::isEngineFault($e)) {
                throw $e;
            }

            return $this->listedCronJob($application, $params, looks: 1) ?? throw $e;
        }
    }

    /**
     * An Engine 5xx on a cron write. An older Engine writes the crontab and
     * then answers 503 "container … is not running" for a change it kept, so
     * the list is read once: a change it shows has succeeded, one it does not
     * keeps the Engine's answer. Otherwise the user would add a duplicate job.
     */
    private static function isEngineFault(EngineRequestException $e): bool
    {
        return $e->engineStatus >= 500;
    }

    /**
     * The job the Engine's list shows with the command, service and five
     * fields of `$params`, as the list presents it; null when no look finds it.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function listedCronJob(Application $application, array $params, int $looks = self::ACCOUNT_LOOKUPS): ?array
    {
        $fields = ['command', 'minute', 'hour', 'day_of_month', 'month', 'day_of_week'];
        $lookup = new AccountsApi($application->engine()->withTimeout(self::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));
        for ($look = 1; $look <= $looks; $look++) {
            try {
                foreach ($lookup->cronJobs($application->engineProject()) as $job) {
                    $job = $this->accounts->cron($job);
                    $same = ($job['service'] ?? null) === ($params['service'] ?? null);
                    foreach ($fields as $field) {
                        $same = $same && trim(Payload::string($job[$field] ?? null)) === trim(Payload::string($params[$field] ?? null));
                    }
                    if ($same) {
                        return $job;
                    }
                }
            } catch (EngineException) {
                // As busy as the create was: the next look may get through.
            }
            if ($look < $looks) {
                Sleep::sleep(self::ACCOUNT_LOOKUP_PAUSE_SECONDS);
            }
        }

        return null;
    }

    /**
     * The job as it is now: the Engine derives its `hash` from the job's line,
     * so an update changes it, and a client that goes on to edit or delete the
     * job needs the new one.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    public function updateCronJob(Application $application, string $hash, array $params): ?array
    {
        $params = $this->cronParams($params);

        return $this->cronWrite($application, function () use ($application, $hash, $params): ?array {
            try {
                return $this->presentedCronJob((new AccountsApi($application->engine()))->updateCronJob($application->engineProject(), $hash, $params));
            } catch (EngineRequestException $e) {
                // See isEngineFault(): the edited job the list shows is the answer.
                if (! self::isEngineFault($e)) {
                    throw $e;
                }

                return $this->listedCronJob($application, $params, looks: 1) ?? throw $e;
            }
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentedCronJob(Response $response): ?array
    {
        // `CronJobResource` comes wrapped in `data`; the API annotation documents the bare job, so take either.
        $job = $response->json('data');
        if (! is_array($job) || ! isset($job['hash'])) {
            $job = $response->json();
        }

        return is_array($job) && isset($job['hash']) ? $this->accounts->cron(Payload::object($job)) : null;
    }

    /**
     * A job without a service sends none: the Engine refuses the field on PHP
     * hosting, and on a container project it answers its own `service` 422.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function cronParams(array $params): array
    {
        if (($params['service'] ?? null) === null) {
            unset($params['service']);
        }

        return $params;
    }

    public function deleteCronJob(Application $application, string $hash): void
    {
        $this->cronWrite($application, function () use ($application, $hash): void {
            try {
                (new AccountsApi($application->engine()))->deleteCronJob($application->engineProject(), $hash);
            } catch (EngineRequestException $e) {
                // See isEngineFault(): a job the list no longer shows is deleted.
                if (! self::isEngineFault($e) || $this->listsCronJob($application, $hash) !== false) {
                    throw $e;
                }
            }
        });
    }

    /**
     * Whether the Engine's list holds the job with this hash; null when the
     * list cannot be read.
     */
    private function listsCronJob(Application $application, string $hash): ?bool
    {
        try {
            $jobs = (new AccountsApi($application->engine()->withTimeout(self::ACCOUNT_LOOKUP_TIMEOUT_SECONDS)))->cronJobs($application->engineProject());
        } catch (EngineException) {
            return null;
        }
        foreach ($jobs as $job) {
            if ($this->accounts->cron($job)['hash'] === $hash) {
                return true;
            }
        }

        return false;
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
     * still being added.
     *
     * @param  array<string, mixed>  $params
     */
    public function createDomain(Application $application, array $params): bool
    {
        // The plan's blacklists, as a new project's domain step checks them.
        app(PlanDomainGuard::class)->assertProjectAllows($application, [Payload::string($params['domain'] ?? null), ...Payload::strings($params['aliases'] ?? null)]);
        app(PlanDomainGuard::class)->assertProjectZoneFree($application, Payload::string($params['domain'] ?? null));
        $params = $this->asOwnSubdomain($application, $params);
        $name = strtolower(trim(Payload::string($params['domain'] ?? null)));
        // A delete of the same name meanwhile answers 409, not the Engine's
        // "not found" for a domain that is listed a moment later. A second
        // create of the name goes on without the lock: the Engine refuses it.
        $lock = self::domainCreateLock($application, $name);
        try {
            $held = $lock->block(2);
        } catch (LockTimeoutException) {
            $held = false;
        }
        try {
            $confirmed = $this->writeDomain(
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
        if ($confirmed) {
            ProjectDomainCreated::dispatch($application, Payload::string($params['domain'] ?? null), Payload::string($params['type'] ?? null));
        }

        return $confirmed;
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

        $inUse = array_flip(array_map(static fn (string $known): string => strtolower(trim($known)), $this->applications->domainsInUse()));
        foreach (Payload::strings(AddonDomain::withWwwAlias($params)['aliases'] ?? null) as $alias) {
            $alias = strtolower(trim($alias));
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

        $name = strtolower(trim(Payload::string($params['domain'] ?? null)));
        $parent = null;
        foreach ($listed as $row) {
            $domain = strtolower(trim(Payload::string($row['domain'] ?? null)));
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
    public function updateDomain(Application $application, string $domain, array $params): void
    {
        if (is_array($params['aliases'] ?? null)) {
            app(PlanDomainGuard::class)->assertProjectAllows($application, Payload::strings($params['aliases']), 'aliases');
        }
        if (array_key_exists('document_root', $params)) {
            app(ProxiedDomains::class)->assertDocumentRootServed($application, $domain, Payload::string($params['document_root']));
        }
        // A redirect of the main domain would send the project's own URL away;
        // refuse it before the Engine is called. Switching an old one off stays
        // allowed. Names compare without case, and the Engine's own
        // `type: main` row counts too, in case the mirror names another domain.
        if (filter_var($params['redirect_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && (self::isMainDomain($application, $domain) || $this->isEngineMainDomain($application, $domain))) {
            throw ValidationException::withMessages(['redirect_enabled' => [self::MAIN_DOMAIN_REDIRECT]]);
        }

        $this->writeDomain(
            $application,
            static fn (DomainsApi $domains) => $domains->updateDomain($application->engineProject(), $domain, $params),
            static fn (array $listed): bool => self::showsUpdate(self::listedDomain($listed, $domain), $params),
        );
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
     * Whether the route's domain is the project's main domain, in any letter
     * case.
     */
    private static function isMainDomain(Application $application, string $domain): bool
    {
        return strcasecmp($domain, (string) $application->domain) === 0;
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
            ProjectDomainDeleted::dispatch($application, $domain, '');
        }

        return $confirmed;
    }

    /**
     * Held by a domain create from before its Engine call until the answer.
     */
    public static function domainCreateLock(Application $application, string $domain): Lock
    {
        return Cache::lock('client-area:domain-create:'.$application->id.':'.sha1(strtolower(trim($domain))), self::DOMAIN_CREATE_LOCK_SECONDS);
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
        for ($look = 1; $look <= self::ACCOUNT_LOOKUPS; $look++) {
            try {
                if ($applied($lookup->domains($application->engineProject()))) {
                    return $listingConfirms;
                }
            } catch (EngineException) {
                // As busy as the write was: the next look may get through.
            }
            if ($look < self::ACCOUNT_LOOKUPS) {
                Sleep::sleep(self::ACCOUNT_LOOKUP_PAUSE_SECONDS);
            }
        }

        if ($pendingWhenUnconfirmed) {
            return false;
        }

        throw $slow;
    }

    /**
     * The Engine's row of a domain (names compare without case), or null.
     *
     * @param  list<array<string, mixed>>  $listed
     * @return array<string, mixed>|null
     */
    private static function listedDomain(array $listed, string $domain): ?array
    {
        $domain = strtolower(trim($domain));
        foreach ($listed as $row) {
            if (strtolower(Payload::string($row['domain'] ?? null)) === $domain) {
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
                    $names = array_map(static fn (string $name): string => strtolower(trim($name)), Payload::strings($list));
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

        $this->domainSwitcher->switch($application, $domain);
    }

    /**
     * The SSL providers the CA can order from. The single-server Engine issues
     * Let's Encrypt itself, so this is a constant.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function sslOffer(): array
    {
        return [
            ['id' => 1, 'name' => "Let's Encrypt", 'slug' => 'lets-encrypt'],
        ];
    }

    /**
     * The project's Engine name for the domain, or the old 422 when the domain
     * is not one of the project's.
     *
     * @throws ValidationException
     */
    private function assertDomainBelongsTo(Application $application, string $domain): string
    {
        $match = $this->projectDomain($application, $domain);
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
     * The installed certificate, or null when the Engine has none (404). A
     * domain that is not the project's answers the old key-0 422 `Invalid domain`.
     *
     * A domain added with SSL off has no certificate, while port 443 still
     * serves the host's fallback one, so it answers null without asking the Engine.
     *
     * @return array{data: array<string, mixed>|null}
     */
    public function installedSslCert(Application $application, string $domain, ?string $field = null): array
    {
        $match = $this->projectDomain($application, $domain);
        if ($match === null) {
            throw ValidationException::withMessages($field === null ? ['Invalid domain'] : [$field => ['Invalid domain']]);
        }
        if ((bool) (Payload::object($match['details'] ?? null)['ssl_disabled'] ?? false)) {
            return ['data' => null];
        }

        return ['data' => $this->serverCertificate($application, Payload::string($match['domain'] ?? ''))];
    }

    /**
     * How long one Engine `ssl-check` answer is reused: a check makes two TLS
     * handshakes and the Domains page reads it twice per domain. Installing or
     * requesting a certificate forgets it.
     */
    private const SSL_CHECK_TTL_SECONDS = 30;

    /**
     * The Engine runs only a few `ssl-check`s at once and answers one more
     * 429 with `Retry-After`; a domain add or a certificate install on the
     * same Engine takes those slots for a few seconds. The read waits once,
     * at most this long, and then shows the installed certificate instead.
     */
    private const int SSL_CHECK_BUSY_WAIT_SECONDS = 5;

    /** The wait when the Engine names none (before 2.5.1). */
    private const int SSL_CHECK_BUSY_DEFAULT_WAIT_SECONDS = 2;

    /**
     * The certificate a project domain really serves to visitors, from the
     * Engine's live `ssl-check`, with its verdict; null when nothing served
     * one. An Engine without the route falls back to the installed certificate.
     * `points_here` is also true for a domain served through a tunnel of its
     * own name ({@see withTunnelVerdict()}).
     *
     * @return array<string, mixed>|null
     */
    public function servedCertificate(Application $application, string $domain): ?array
    {
        $check = $this->sslCheck($application, $domain);

        return $check === null
            ? $this->engineCertificate($application, $domain)
            : $this->certificates->presentServed($check);
    }

    /**
     * The certificate the project's webserver really serves for the domain
     * (`ssl-check`'s `engine` side), in the installed route's shape; null
     * when it served none. The installed file stands in when the Engine has no
     * `ssl-check` or could not tell where the webserver listens.
     *
     * @return array<string, mixed>|null
     */
    public function serverCertificate(Application $application, string $domain): ?array
    {
        $check = $this->sslCheck($application, $domain);
        if ($check === null || ! is_array($check['engine'] ?? null)) {
            return $this->certificates->presentInstalled($this->readInstalledSslCert($application, $domain));
        }

        $served = $this->certificates->presentServed($check, 'engine');

        return $served === null ? null : ['id' => ''] + $served;
    }

    /**
     * The Engine's `ssl-check` for a project domain, reused for
     * {@see SSL_CHECK_TTL_SECONDS}; null on an Engine without the route (404)
     * and while the Engine stays too busy to run it (429), which is not kept.
     *
     * @return array<string, mixed>|null
     */
    private function sslCheck(Application $application, string $domain): ?array
    {
        $key = self::sslCheckKey($application, $domain);
        /** @var mixed $cached */
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return Payload::object($cached);
        }

        $api = new DomainsApi($application->engine());
        try {
            try {
                $check = $api->sslCheck($application->engineProject(), $domain);
            } catch (EngineRequestException $e) {
                if ($e->engineStatus !== 429) {
                    throw $e;
                }
                Sleep::sleep(self::sslCheckBusyWait($e));
                $check = $api->sslCheck($application->engineProject(), $domain);
            }
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404 && $e->engineStatus !== 429) {
                throw $e;
            }

            return null;
        }

        $check = $this->withTunnelVerdict($application, $domain, $check);

        Cache::put($key, $check, self::SSL_CHECK_TTL_SECONDS);

        return $check;
    }

    /**
     * The Engine sets `dns.points_here` only by comparing the domain's DNS
     * with the project's IPs, which a domain served through a tunnel never
     * matches. Such a domain counts as pointing here when one of its tunnels
     * has the domain's own name; a failed tunnel read keeps the Engine's verdict.
     *
     * @param  array<string, mixed>  $check  Engine `SslCheck` data
     * @return array<string, mixed>
     */
    private function withTunnelVerdict(Application $application, string $domain, array $check): array
    {
        $dns = Payload::object($check['dns'] ?? null);
        if (($dns['points_here'] ?? null) !== false) {
            return $check;
        }

        try {
            $tunnels = (new DomainsApi($application->engine()))->tunnels($application->engineProject(), $domain);
        } catch (EngineException $e) {
            if (! $e instanceof EngineRequestException || $e->engineStatus !== 404) {
                report($e);
            }

            return $check;
        }

        foreach ($tunnels as $tunnel) {
            $hostname = Payload::nullableString($tunnel['hostname'] ?? null);
            if ($hostname !== null && strtolower($hostname) === strtolower($domain)) {
                $check['dns'] = ['points_here' => true, 'tunnel' => Payload::nullableString($tunnel['provider'] ?? null)] + $dns;

                return $check;
            }
        }

        return $check;
    }

    /** The Engine's `Retry-After` in seconds, within 1 and {@see SSL_CHECK_BUSY_WAIT_SECONDS}. */
    private static function sslCheckBusyWait(EngineRequestException $e): int
    {
        $header = trim((string) $e->response?->header('Retry-After'));
        $seconds = ctype_digit($header) ? (int) $header : self::SSL_CHECK_BUSY_DEFAULT_WAIT_SECONDS;

        return max(1, min(self::SSL_CHECK_BUSY_WAIT_SECONDS, $seconds));
    }

    private function forgetSslCheck(Application $application, string $domain): void
    {
        Cache::forget(self::sslCheckKey($application, $domain));
    }

    private static function sslCheckKey(Application $application, string $domain): string
    {
        // `shop.example.com.` is the same name: an install under it must forget the check read under the plain one.
        return 'client-area.ssl-check:'.$application->engine_id.':'.$application->engineProject()->username.':'.rtrim(strtolower($domain), '.');
    }

    /**
     * The certificate the Engine holds for a project domain with its validity
     * verdict, in the installed route's shape without the empty `id`; null
     * when the Engine has none (or does not know the domain). The detected
     * routes read this instead of opening a TLS socket from the panel.
     *
     * @return array<string, mixed>|null
     */
    public function engineCertificate(Application $application, string $domain): ?array
    {
        $presented = $this->certificates->presentInstalled($this->readInstalledSslCert($application, $domain));

        return $presented === null ? null : array_diff_key($presented, ['id' => true]);
    }

    /**
     * The Engine's installed certificate for the domain, or null on a 404.
     *
     * @return array<string, mixed>|null
     */
    private function readInstalledSslCert(Application $application, string $domain): ?array
    {
        try {
            return (new DomainsApi($application->engine()))->installedSslCert($application->engineProject(), $domain);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus !== 404) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * The project's own domain row from `GET domains`, or null. The CA sends
     * the domain back as shown, without `www.`: an exact name wins, otherwise
     * the presented main domain matches the mirrored one.
     *
     * @return array<string, mixed>|null
     */
    private function projectDomain(Application $application, string $domain): ?array
    {
        $domains = (new DomainsApi($application->engine()))->domains($application->engineProject());

        // A domain name is case-insensitive: the Engine keeps it in lower case and
        // the install and order routes accept any case, so the reads do too.
        foreach ([$domain, $application->engineDomainName($domain)] as $name) {
            foreach ($domains as $candidate) {
                if (is_string($candidate['domain'] ?? null) && strcasecmp($candidate['domain'], $name) === 0) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * The Engine name for a domain the CA sent to a route that does not list
     * the project's domains: only the presented main domain
     * costs one `GET domains`, where a domain of exactly that name still wins.
     */
    private function engineDomain(Application $application, string $domain): string
    {
        if ($application->engineDomainName($domain) === $domain) {
            return $domain;
        }

        $match = $this->projectDomain($application, $domain);

        return $match === null ? $domain : Payload::string($match['domain'] ?? '');
    }

    /**
     * The certificate order's Engine call may take this long (the HTTP-01
     * validation and the issuance), under nginx's 60 s for the `/api` request.
     */
    public const int SSL_ORDER_TIMEOUT_SECONDS = 50;

    /**
     * Orders the certificate. An Engine that has not answered within
     * {@see SSL_ORDER_TIMEOUT_SECONDS} is still working on it: the order is
     * pending (`pending: true`, no error) and {@see WatchSslOrderJob} tells
     * the open pages once the certificate is there.
     *
     * @return array{data: array<string, mixed>, pending?: true}
     */
    public function requestSslCert(Application $application, string $domain): array
    {
        $engineDomain = $this->engineDomain($application, $domain);
        try {
            $order = (new DomainsApi($application->engine()->withTimeout(self::SSL_ORDER_TIMEOUT_SECONDS)))->requestSslCert($application->engineProject(), $engineDomain);
        } catch (EngineUnavailableException $e) {
            if (! $e->answeredTooSlowly()) {
                throw $e;
            }
            $this->forgetSslCheck($application, $engineDomain);
            WatchSslOrderJob::dispatch($application->id, $engineDomain)->delay(now()->addSeconds(WatchSslOrderJob::POLL_SECONDS));

            return ['data' => [], 'pending' => true];
        }
        $this->forgetSslCheck($application, $engineDomain);

        // The Engine issues the requested certificate within the call; broadcast
        // only when it did, so an open page does not clear a pending order.
        if ($this->installedCertificateAfterOrder($application, $engineDomain)) {
            $this->broadcastSslInstalled($application);
        }

        return ['data' => $order];
    }

    /**
     * Whether the Engine would issue a certificate for the domain, asked before
     * an order so the SSL dialog can say why it will not. The Engine's
     * `request-ssl-cert` dry run answers without contacting the authority and
     * does not resolve DNS, so an eligible name can still fail the order. An
     * Engine that cannot answer leaves both null and the dialog orders as usual.
     *
     * @return array{issuable: ?bool, reason: ?string}
     */
    public function sslEligibility(Application $application, string $domain): array
    {
        $engineDomain = $this->engineDomain($application, $domain);
        try {
            $plan = (new DomainsApi($application->engine()))->requestSslCert($application->engineProject(), $engineDomain, true);
        } catch (EngineRequestException $e) {
            // A name that is not the project's: the order's own 404, not an unknown answer.
            if ($e->engineStatus === 404) {
                throw $e;
            }

            return ['issuable' => null, 'reason' => null];
        } catch (EngineException) {
            return ['issuable' => null, 'reason' => null];
        }

        $reason = Payload::nullableString($plan['ineligible_reason'] ?? null);
        $reason = $reason === null || trim($reason) === '' ? null : EngineText::forClient(EngineText::friendly($reason) ?? $reason);
        $issuable = $plan['issuable'] ?? null;

        return [
            'issuable' => is_bool($issuable) ? $issuable : $reason === null,
            'reason' => $reason,
        ];
    }

    /**
     * Tells the project's open pages that a certificate changed. A push that
     * cannot be delivered is reported, never turned into a failed SSL write.
     */
    private function broadcastSslInstalled(Application $application): void
    {
        try {
            SslCertificateInstalled::forEveryone($application);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Whether the Engine holds a certificate for the domain now; when it does
     * the open pages are told, as after an order that finished in its call.
     */
    public function announceInstalledCertificate(Application $application, string $engineDomain): bool
    {
        $this->forgetSslCheck($application, $engineDomain);
        if (! $this->installedCertificateAfterOrder($application, $engineDomain)) {
            return false;
        }
        $this->broadcastSslInstalled($application);

        return true;
    }

    private function installedCertificateAfterOrder(Application $application, string $domain): bool
    {
        try {
            return $this->readInstalledSslCert($application, $domain) !== null;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** The Engine's install-ssl-cert fields under the names the Client Area sends them. */
    private const array SSL_INSTALL_FIELDS = ['cert' => 'certificate', 'ca' => 'cabundle'];

    /**
     * A project still being created (`pending`) refuses the upload as the
     * onboarding deploy does: the create would write the project's own
     * certificate over it.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException  keyed `domain` while the project is pending
     */
    public function installSslCert(Application $application, string $domain, array $params): void
    {
        if ($application->status === 'pending') {
            throw ValidationException::withMessages(['domain' => [ProvisionWaiter::STILL_CREATING]]);
        }
        // `shop.example.com.` is the plain name: the Engine installs it there,
        // and the reads and the delete only know that form.
        $engineDomain = $this->engineDomain($application, rtrim($domain, '.'));
        $certificate = Payload::string($params['certificate'] ?? '');
        try {
            (new DomainsApi($application->engine()))->installSslCert($application->engineProject(), $engineDomain, [
                'cert' => $certificate,
                'key' => Payload::string($params['key'] ?? ''),
                'ca' => Payload::string($params['cabundle'] ?? ''),
            ]);
        } catch (EngineUnavailableException $e) {
            // The Engine took the install and did not answer in time (installs
            // of one project wait for each other there). A domain that carries
            // the sent certificate now was installed; anything else keeps the 503.
            if (! $e->answeredTooSlowly() || ! $this->installedMeanwhile($application, $engineDomain, $certificate)) {
                throw $e;
            }
        } catch (EngineValidationException $e) {
            // The Engine names its own fields (`cert`, `ca`); the dialog marks
            // the field it sent (`certificate`, `cabundle`), so the refusal
            // comes back under those names.
            throw $e->withFieldsRenamed(static fn (string $field): string => self::SSL_INSTALL_FIELDS[$field] ?? $field);
        }
        $this->forgetSslCheck($application, $engineDomain);

        // The Engine installed the certificate in this call, so every open page
        // of the project can show it without a reload.
        $this->broadcastSslInstalled($application);
    }

    /** The look at the domain after an install the Engine did not answer in time: well inside the gateway's 60 s. */
    public const int SSL_INSTALL_LOOKUP_TIMEOUT_SECONDS = 10;

    /**
     * Whether the domain carries `$certificate` now: the same certificate by
     * its SHA-256 fingerprint (the same PEM text where one does not parse).
     * False when the look fails too.
     */
    private function installedMeanwhile(Application $application, string $engineDomain, string $certificate): bool
    {
        try {
            // Engine: core/app/Http/Controllers/User/DomainController.php -> DomainController::installedSslCert
            $installed = (new DomainsApi($application->engine()->withTimeout(self::SSL_INSTALL_LOOKUP_TIMEOUT_SECONDS)))
                ->installedSslCert($application->engineProject(), $engineDomain);
        } catch (EngineException) {
            return false;
        }

        return self::sameCertificate(Payload::nullableString($installed['certificate'] ?? null) ?? '', $certificate);
    }

    private static function sameCertificate(string $installed, string $sent): bool
    {
        if (trim($installed) === '' || trim($sent) === '') {
            return false;
        }
        $fingerprint = static fn (string $pem): ?string => ($print = @openssl_x509_fingerprint($pem, 'sha256')) === false ? null : $print;
        $a = $fingerprint($installed);
        $b = $fingerprint($sent);
        if ($a !== null && $b !== null) {
            return hash_equals($a, $b);
        }

        return preg_replace('/\s+/', '', $installed) === preg_replace('/\s+/', '', $sent);
    }

    /**
     * An Engine that predates the certificate removal route answers 405 (the
     * path serves a GET) or 404 (no such path); the panel says in plain words
     * that the server cannot do it rather than pass the framework's answer on.
     */
    public const SSL_REMOVE_UNAVAILABLE = 'This server\'s Engine cannot remove a certificate yet.';

    /**
     * Removes the certificate installed on the project's domain and answers the
     * one the Engine gives it back (the certificate a new domain gets), in the
     * installed route's shape. The Engine's 404/405 there is the Engine that
     * predates the route, refused in the panel's own words.
     *
     * @return array{data: array<string, mixed>|null}
     */
    public function removeSslCert(Application $application, string $domain): array
    {
        $match = $this->projectDomain($application, $domain);
        if ($match === null) {
            throw ValidationException::withMessages(['Invalid domain']);
        }
        $engineDomain = Payload::string($match['domain'] ?? '');

        try {
            $certificate = (new DomainsApi($application->engine()))->removeSslCert($application->engineProject(), $engineDomain);
        } catch (EngineRequestException $e) {
            if (! in_array($e->engineStatus, [404, 405], true)) {
                throw $e;
            }

            throw ValidationException::withMessages(['domain' => self::SSL_REMOVE_UNAVAILABLE]);
        }

        // The served certificate changed: a cached ssl-check would answer the old one.
        $this->forgetSslCheck($application, $engineDomain);
        $this->broadcastSslInstalled($application);

        return ['data' => $this->certificates->presentInstalled($certificate)];
    }

    /**
     * The forced-HTTPS setting of one domain, shaped as the CA reads it.
     *
     * @return array{data: array<string, mixed>}
     */
    public function sslSettings(Application $application, string $domain, Authenticatable $user): array
    {
        $match = $this->projectDomain($application, $domain);

        if ($match === null) {
            // A foreign domain is a 404, not a validation error, as in the old panel.
            abort(404);
        }
        $domain = Payload::string($match['domain'] ?? '');

        $details = Payload::object($match['details'] ?? null);

        // Membership was checked by one `GET domains` above. The settings shape
        // is the full old `getSslInfo` certificate, unlike the installed route's six keys.
        $certificate = $this->certificates->present($this->readInstalledSslCert($application, $domain));
        // Judged by what the webserver really serves, not by the file: the file
        // keeps the PEM and the names.
        $check = $certificate === null ? null : $this->sslCheck($application, $domain);
        $served = $check === null ? null : $this->certificates->presentServed($check, 'engine');
        if ($certificate !== null && $served !== null) {
            $certificate = $this->certificates->judgedByServed($certificate, $served);
        }

        return ['data' => [
            'certificate_installed' => $certificate !== null,
            'certificate' => $certificate,
            'can_https_redirect' => $certificate !== null,
            // The account's other projects on the same domain; the CA filters
            // out the current one.
            'domain_shared_instances' => $this->sharedInstances($application, $domain, $user),
            'force_https_redirect' => (bool) ($details['force_https_redirect'] ?? false),
        ]];
    }

    /**
     * @return list<array{id: int, name: string, url: string}>
     */
    private function sharedInstances(Application $application, string $domain, Authenticatable $user): array
    {
        /** @var list<array{id: int, name: string, url: string}> $instances */
        $instances = $this->applications->forUser($user, false)
            ->filter(fn (Application $item): bool => (string) $item->domain === $domain)
            ->map(static fn (Application $item): array => [
                'id' => $item->id,
                'name' => (string) ($item->name ?? ''),
                'url' => $item->url(),
            ])
            ->values()
            ->all();

        return $instances;
    }

    public function setSslSettings(Application $application, string $domain, bool $forceHttps): void
    {
        // A domain that is not the project's answers 404 before any Engine write.
        $match = $this->projectDomain($application, $domain);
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
        // The plan's versions only.
        $this->phpVersions->assertPermitted($application, $version);

        try {
            (new DomainsApi($application->engine()))->setPhpVersion($application->engineProject(), $domain, ['version' => $version]);
        } catch (EngineUnavailableException $e) {
            // The Engine stores the version, then rebuilds the domain's PHP
            // handler in the same call: a late answer for a version it already
            // shows is a change made. Otherwise the timeout stands.
            if (! $e->answeredTooSlowly() || ! $this->showsPhpVersion($application, $domain, $version)) {
                throw $e;
            }
        }
    }

    /**
     * Whether the Engine already answers $version for the domain, read with
     * the short lookups {@see writeDomain()} uses after a slow write.
     */
    private function showsPhpVersion(Application $application, string $domain, string $version): bool
    {
        $lookup = new DomainsApi($application->engine()->withTimeout(self::ACCOUNT_LOOKUP_TIMEOUT_SECONDS));
        for ($look = 1; $look <= self::ACCOUNT_LOOKUPS; $look++) {
            try {
                if ($lookup->phpVersion($application->engineProject(), $domain) === $version) {
                    return true;
                }
            } catch (EngineException) {
                // As busy as the write was: the next look may get through.
            }
            if ($look < self::ACCOUNT_LOOKUPS) {
                Sleep::sleep(self::ACCOUNT_LOOKUP_PAUSE_SECONDS);
            }
        }

        return false;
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

        $directives = [];
        foreach (array_keys($settings) as $directive) {
            $directives[] = ['directive' => $directive, 'value' => $settings[$directive]];
        }

        // The settings the guide names are listed with an empty value until the
        // domain sets them, so the dialog offers them without a name to type.
        foreach (self::SUGGESTED_PHP_DIRECTIVES as $directive) {
            if (! array_key_exists($directive, $settings)) {
                $directives[] = ['directive' => $directive, 'value' => ''];
            }
        }

        return [
            'configurable' => true,
            'custom_directives' => true,
            'directives' => $directives,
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

        // Whether a name is a directive is the Engine's to say: it checks it
        // against the domain's own PHP version (passed on by phpValueRefusal()).
        // The panel's own PHP lacks the extensions and older versions a domain
        // runs. Only a name that cannot be a directive at all keeps the key-0
        // `invalid_php_directive` text.
        foreach ($settings as $directive => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', (string) $directive) !== 1) {
                throw ValidationException::withMessages(['Invalid PHP directive: '.$directive.'.']);
            }

            if (is_string($value) && preg_match("/[\n\x00]/", $value)) {
                throw ValidationException::withMessages(['settings' => ['Invalid directive value.']]);
            }

            // A cleared setting stays out of the map, which the Engine replaces whole: its file loses that directive.
            if ($value === null || $value === '') {
                unset($settings[$directive]);
            }
        }

        try {
            (new DomainsApi($application->engine()))->setPhpDirectives($application->engineProject(), $domain, ['settings' => $settings]);
        } catch (EngineValidationException $refusal) {
            throw $this->phpValueRefusal($refusal, $settings) ?? $refusal;
        }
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

    /**
     * @return array{data: list<string>}
     */
    public function phpVersions(Application $application): array
    {
        // Only the versions the plan allows.
        return ['data' => $this->phpVersions->filter($application, (new DomainsApi($application->engine()))->availablePhpVersions())];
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

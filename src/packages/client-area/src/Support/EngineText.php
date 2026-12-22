<?php

namespace PanelAlpha\ClientArea\Support;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PanelAlpha\ClientArea\Contracts\CommunityPanel;
use PanelAlpha\ClientArea\Contracts\ServerTextForClients;
use PanelAlpha\EngineClient\Support\PgsqlRefusal;

/**
 * The Engine's own refusal texts (`DeployBusyException`, `ProjectBusyException`,
 * validation messages) name Engine paths, task ids, internal instructions
 * ("Follow it with GET /tasks/48") and absolute server paths (`/home/<u>/…`,
 * `/var/lib/panelalpha/…`) that the customer must not see.
 *
 * Those fragments are replaced by neutral placeholders while the rest of the
 * Engine's reason survives: a permanent "permission denied"
 * must not be flattened into the transient "project is busy" text. The full
 * message is logged for operators.
 *
 * {@see friendly()} is the one table for the known refusals: a pending
 * project, a refused deploy key, a shared-zone certificate and a PHP error each
 * become one plain sentence. It is pure; the callers decide where to log.
 */
final class EngineText
{
    /** The Client-Area message when an Engine refusal is a busy 409. */
    public const string SAFE_REFUSAL = 'The project is busy with another operation. Please try again later.';

    /** The Client-Area field-error message when a 422 names Engine internals. */
    public const string SAFE_VALIDATION = 'The Engine rejected the request.';

    /**
     * The Client-Area message while a freshly created project's Engine create
     * task still runs: the Engine refuses the operation with a busy 409 or an
     * "Invalid action" 422, which does not tell the customer why.
     * Kept in both cases, with the status the Engine (or the old guard)
     * used.
     */
    public const string STILL_PREPARING = 'The project is still being prepared. Please try again in a moment.';

    /** SSH connect: the Engine refused the deploy key (`git_ssh_key_refused`). */
    public const string SSH_KEY_REFUSED = 'The repository did not accept the key. Check that you added it to this repository.';

    /** SSH connect: every other failure, so the customer sees one sentence. */
    public const string SSH_CONNECT_FAILED = 'Could not connect. Check the address and the key.';

    /**
     * A write into a suspended project (409 `project_suspended`): the Engine's
     * own text names the project's internal account.
     */
    public const string PROJECT_SUSPENDED = 'This project is suspended, so its files and settings cannot be changed.';

    /** The server could not create a deploy key (503 `deploy_key_keygen_failed`). */
    public const string DEPLOY_KEY_FAILED = 'This server could not create a deploy key. Please try again later or contact support.';

    /** When the Engine does not answer at all; its own text, with its address, stays in the log. */
    public const string SAFE_UNAVAILABLE = 'The server did not answer in time. Please try again in a moment.';

    /** A certificate for a name under a shared zone (the Engine's `shared_zone_issuance` refusal). */
    public const string SHARED_ZONE_REFUSED = 'This name is under a shared zone; use your own domain or ask the server administrator.';

    /**
     * The Engine's web server refused the configuration a change renders (409
     * `webserver_config_rejected`): nothing was put in place and
     * the sites keep what they had. Followed by nginx's line when the Engine
     * gives it, see {@see webserverRejected()}.
     */
    public const string WEBSERVER_REJECTED = 'The web server refused this configuration';

    /** The Engine's code for {@see WEBSERVER_REJECTED}. */
    public const string WEBSERVER_REJECTED_CODE = 'webserver_config_rejected';

    /** A PHP error text from a failed Engine step. Read after "Installation of <name> failed.". */
    public const string INTERNAL_ERROR_DETAIL = 'The server ran into an internal error. Please try again later or contact support.';

    /** Placeholder for an absolute home or system path. */
    public const string REDACTED_PATH = '[path]';

    /** Placeholder for a task id (`/tasks/48`, `task 55`). */
    public const string REDACTED_TASK = '[task]';

    /** Placeholder for an Engine API path (`/api/…`, `api/projects/…`). */
    public const string REDACTED_ENDPOINT = '[engine endpoint]';

    /** Placeholder for an HTTP method plus URI (`GET /tasks/48`). */
    public const string REDACTED_REQUEST = '[engine request]';

    /**
     * Known Engine `problems[].code` values and the user-safe sentence the CA
     * gets instead of the Engine's own text. The Engine's refusals instruct the
     * API caller ("Create the project with `template: dind`"), which a customer
     * must never read.
     *
     * @var array<string, string>
     */
    private const PROBLEM_MESSAGES = [
        'project_not_eligible' => 'This project cannot be deployed from git. Create a new project instead.',
        'source_already_attached' => 'This project already deploys from a git repository.',
    ];

    /**
     * The Engine only reads this backup store (409 `backup_container_read_only`):
     * a backup into it, a schedule pointing at it, and a delete
     * of a backup, a template or a project whose backups sit in it are refused.
     */
    public const string READ_ONLY_STORE = 'This backup storage is read-only on this server: nothing can be saved into it or deleted from it. Choose another backup storage, or ask your provider.';

    /**
     * The archive a deploy names is not in the project (`Archive not found: <home path>`): a redeploy of an archive the
     * first deploy already used up, or one deleted since its upload. The Engine's text names the home path, which the
     * leak check would hide behind the generic refusal.
     */
    public const string ARCHIVE_NOT_FOUND = 'The archive was not found on the server. Upload it again.';

    /**
     * The Engine refuses a WordPress import whose source cannot reach it (`engine_address_private`, or the source's
     * migrator refusing a private address). Its text tells an operator to change the Engine's IPv4, NAT map or
     * `EGRESS_ALLOW_PRIVATE`, which a client cannot do; the operator keeps it in the log and the Admin Area.
     */
    public const string IMPORT_UNREACHABLE = 'The site could not be imported: this server cannot receive it from the source site. Please contact your hosting provider.';

    /**
     * An uploaded archive its own tool cannot list: empty, damaged or another format under the name. The Engine's text
     * appends that tool's raw output (`unzip said: ...`, `zipinfo: ...`), which tells the customer nothing they can act on.
     */
    public const string UNREADABLE_ARCHIVE = 'The archive is empty, damaged or not a .zip or .tar.gz archive. Create the archive again and upload it.';

    /**
     * WP-CLI found no WordPress in the project. WP-CLI's text names the project's home path, which the leak check
     * would hide behind the generic refusal.
     */
    public const string NOT_WORDPRESS = 'This project is not a WordPress installation.';

    /**
     * WP-CLI found no `wp-config.php` where it looked (`Error: 'wp-config.php' not found.`), followed by its hint to run
     * `wp config create`, which a client cannot do.
     */
    public const string WP_CONFIG_MISSING = 'The WordPress configuration file wp-config.php is missing on the site.';

    /**
     * WP-CLI's lookup of a plugin or theme WordPress.org does not have, as the Engine's and a control panel's WP-CLI
     * word it. The name is what the client typed.
     */
    private const array MISSING_EXTENSION = [
        "/\\bThe '(?<name>[^']+)' (?<kind>plugin|theme) could not be found\\b/",
        "/\\bCouldn't find '(?<name>[^']+)' in the WordPress\\.org (?<kind>plugin|theme) directory\\b/",
    ];

    /**
     * WordPress cannot reach the database its wp-config.php names, so a list
     * that reads the database must not read as one with nothing installed.
     */
    public const string DATABASE_UNREACHABLE = 'WordPress cannot connect to its database, so the site cannot be read. Check the database settings in wp-config.php, or try again once the database is back.';

    /**
     * A database dump written directly into the project home (422 `file_in_home_root`): on PHP hosting the top of the
     * home belongs to root, so a bare file name always fails. The Engine's text names the home path, which the leak
     * check would hide behind the generic refusal.
     */
    public const string DUMP_IN_HOME_ROOT = 'The top of the project home cannot hold files. Choose a file in a folder below it, such as the domain folder: example.com/backup.sql.';

    /** A dump or import file outside the project, `..` that climbs out included (422 `file_outside_project`). */
    public const string DUMP_OUTSIDE_PROJECT = 'The file must be inside the project. Give a path relative to the project home, such as example.com/backup.sql, or on a project that runs in its own containers one relative to the WordPress directory.';

    /**
     * WordPress gave up on WordPress.org or a download (`translations_api()`, `plugins_api()`, a package's
     * `Download failed.`; a slow answer runs past WordPress's own few-second limit). Its text is an HTML sentence with
     * a support-forum link and cURL's raw error.
     */
    public const string WORDPRESS_DOWNLOAD_FAILED = 'WordPress could not download what it needs: the connection to WordPress.org or the download server failed or took too long. Please try again in a moment.';

    /** WP-CLI or mysql cannot read the file to import (`Import file missing or not readable: <path>`, `Can't read from a directory '<path>'`). */
    public const string IMPORT_FILE_MISSING = 'The SQL file was not found in the project or cannot be read. Upload it first, then give its path relative to the project home, such as example.com/backup.sql.';

    /** The Engine's default backup store cannot be made read-only (409 `container_is_default`). */
    public const string DEFAULT_STORE_STAYS_WRITABLE = 'This is the server\'s default backup storage, so it cannot be made read-only. Make another storage the default first.';

    /**
     * A backup holding PostgreSQL databases is restored only into the project
     * it was taken of (422 `restore_into_pgsql_unsupported`):
     * a restore into a new project, from a live project's backup, a kept
     * backup or a backup in a store ({@see PgsqlRefusal}).
     */
    public const string PGSQL_BACKUP = 'This backup has PostgreSQL databases, which can\'t be restored into another project yet.';

    /** A template holding PostgreSQL databases makes no site (the same refusal, or a template that is a project copy with them). */
    public const string PGSQL_TEMPLATE = 'This template has PostgreSQL databases, which can\'t be installed into another project yet.';

    /** A project with PostgreSQL databases is not saved as a template (409 `template_pgsql_unsupported`). */
    public const string PGSQL_TEMPLATE_SAVE = 'A project with PostgreSQL databases can\'t be saved as a template yet.';

    /** A project with PostgreSQL databases is not copied into another (422 `copy_pgsql_unsupported`, or its backup refused on another server). */
    public const string PGSQL_COPY = 'A project with PostgreSQL databases can\'t be copied yet.';

    /** A backup's files, or the backup itself, are gone from the backup store. */
    public const string BACKUP_FILES_GONE = 'The backup is no longer in the backup storage.';

    /** The backup store refused a backup's files or could not be reached to take them. */
    public const string BACKUP_NOT_STORED = 'The backup could not be saved in the backup storage. Try again later or contact your provider.';

    /** The backup store could not be reached, read or cleaned up. */
    public const string BACKUP_STORE_FAILED = 'The server could not use the backup storage. Try again later or contact your provider.';

    /**
     * What the Engine says of a backup store that failed, up to the end of the
     * text: it names the operator's store (host, port, bucket) and the objects
     * in it. An administrator needs that; a client reads the sentence.
     *
     * Engine: core/app/Integrations/Storage/Ftp.php:64-176, S3.php:54-125, Local.php:54-170,
     * StorageUnavailableException.php:17, core/app/Lib/Backup/Stored/ProjectBackupLocation.php:63.
     *
     * @var array<string, string>
     */
    private const array BACKUP_STORE_FAILURES = [
        '/\bCould not write backup object: .*/s' => self::BACKUP_NOT_STORED,
        '/\b(?:Backup object not found: |No backup \S+ of \'[^\']*\' with a manifest\.json in this store\b).*/s' => self::BACKUP_FILES_GONE,
        '/\b(?:The backup storage could not be read for |Could not remove backup objects? |Unable to (?:list contents for |delete (?:file|directory) located at |check (?:file |directory )?existence for|read file from location|write file at location)|Error executing "\w+" on "https?:|Cannot connect to \S+:\d+\. Error \d+).*/s' => self::BACKUP_STORE_FAILED,
    ];

    /**
     * Engine `problems[].code` values whose refusal reads as one friendly
     * sentence. A known code decides the text even when the message does not
     * match a pattern below.
     *
     * @var array<string, string>
     */
    private const FRIENDLY_CODES = [
        'project_pending' => self::STILL_PREPARING,
        'engine_address_private' => self::IMPORT_UNREACHABLE,
        'target_pending' => self::STILL_PREPARING,
        // Engine: core/app/Exceptions/ProjectBusyException.php:47-49 (every busy refusal names the internal account).
        'project_busy' => self::SAFE_REFUSAL,
        'project_busy_task' => self::SAFE_REFUSAL,
        // Engine: core/app/Http/Middleware/HoldProjectFileWrite.php:46-50
        'project_suspended' => self::PROJECT_SUSPENDED,
        // Engine: core/app/Lib/Git/DeployKey.php:280-288
        'deploy_key_keygen_failed' => self::DEPLOY_KEY_FAILED,
        'git_ssh_key_refused' => self::SSH_KEY_REFUSED,
        'backup_container_read_only' => self::READ_ONLY_STORE,
        'container_is_default' => self::DEFAULT_STORE_STAYS_WRITABLE,
        'file_in_home_root' => self::DUMP_IN_HOME_ROOT,
        'file_outside_project' => self::DUMP_OUTSIDE_PROJECT,
        PgsqlRefusal::RESTORE_INTO => self::PGSQL_BACKUP,
        PgsqlRefusal::TEMPLATE => self::PGSQL_TEMPLATE_SAVE,
        PgsqlRefusal::COPY => self::PGSQL_COPY,
    ];

    /**
     * A PHP error text: an undefined call, a stack trace, an uncaught throwable
     * or a PHP fatal or parse error line. A `PHP Warning:` is left out on purpose:
     * it does not stop the work, so it must not replace the real cause.
     */
    private const string PHP_ERROR = '/Call to (?:an )?undefined (?:method|function)|Call to a member function|Stack trace:|\bPHP (?:Fatal error|Parse error):|\bUncaught \S*(?:Exception|Error)\b/i';

    /**
     * The plugin or theme folder a path points at. A PHP error in the customer's
     * own code names it, and the customer can act on that name.
     */
    private const string CLIENT_CODE_PATH = '#wp-content/(mu-plugins|plugins|themes)/([A-Za-z0-9._-]+)#';

    /**
     * Engine message patterns, checked in order when no known code applies.
     * Each maps a refusal text to its friendly sentence.
     *
     * @var array<string, string>
     */
    private const FRIENDLY_PATTERNS = [
        '/^Project \'[^\']+\' is pending\.?$/' => self::STILL_PREPARING,
        '/Permission denied \(publickey/i' => self::SSH_KEY_REFUSED,
        '/shared_zone_issuance|a zone every engine in the fleet issues under/i' => self::SHARED_ZONE_REFUSED,
        // Told apart, the two would say whether a file outside the project exists.
        '/^Archive (?:not found: |path is outside the user home directory\b)/' => self::ARCHIVE_NOT_FOUND,
        '/\bis not a public address, so the source site cannot send the transfer\b|\bPanelAlpha Migrator refused to send the transfer\b/' => self::IMPORT_UNREACHABLE,
        '/Could not read [^\n]+?: the file is empty, damaged or not a (?:\.zip|\.tar\.gz) archive\./' => self::UNREADABLE_ARCHIVE,
        '/This does not seem to be a WordPress installation\b/i' => self::NOT_WORDPRESS,
        '/\'wp-config\.php\' not found\b/i' => self::WP_CONFIG_MISSING,
        '/\bError establishing a database connection\b/i' => self::DATABASE_UNREACHABLE,
        '/\bImport file missing or not readable\b|\bCan\'t read from a directory\b/i' => self::IMPORT_FILE_MISSING,
        '/\bSomething may be wrong with WordPress\.org\b/i' => self::WORDPRESS_DOWNLOAD_FAILED,
        '/\bDownload failed\.?[\s"\']*cURL error \d+/i' => self::WORDPRESS_DOWNLOAD_FAILED,
        self::PHP_ERROR => self::INTERNAL_ERROR_DETAIL,
    ];

    /**
     * The friendly sentence for a raw Engine or PHP refusal text, or null when
     * the text is not one of the known refusals (the caller keeps its own rules).
     * Pure: it logs nothing. Known codes are checked first, in the order given,
     * then the message patterns, then a plugin or theme WP-CLI could not find.
     * No friendly sentence matches a pattern, so applying this twice changes
     * nothing.
     *
     * @param  list<string>  $codes  the Engine codes of the refusal (`problems[].code`, top-level `code`)
     */
    public static function friendly(string $message, array $codes = []): ?string
    {
        foreach ($codes as $code) {
            if (isset(self::FRIENDLY_CODES[$code])) {
                return self::FRIENDLY_CODES[$code];
            }
        }

        $trimmed = trim(self::utf8($message));

        return self::clientCodeError($trimmed)
            ?? self::partialImport($trimmed)
            ?? self::refusedSqlFile($trimmed)
            ?? self::knownPattern($trimmed)
            ?? self::missingExtension($trimmed);
    }

    /**
     * WP-CLI's install of a plugin or theme WordPress.org does not have: a
     * warning per lookup, then `Error: No plugins installed.`.
     */
    private static function missingExtension(string $message): ?string
    {
        foreach (self::MISSING_EXTENSION as $pattern) {
            if (preg_match($pattern, $message, $found) === 1) {
                return sprintf('The %s %s could not be found.', $found['kind'], $found['name']);
            }
        }

        return null;
    }

    /**
     * A PHP error from the customer's plugin or theme is theirs to fix: the
     * name of the plugin or theme stays and the rest goes. The name comes only
     * from the error line itself, never from a stack trace frame, where a
     * plugin is often just one caller of an Engine or WP-CLI error.
     */
    private static function clientCodeError(string $message): ?string
    {
        if (preg_match(self::PHP_ERROR, $message) !== 1) {
            return null;
        }

        foreach (preg_split('/\R/u', $message) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#') || str_starts_with($line, 'Stack trace:')) {
                continue;
            }
            if (preg_match(self::PHP_ERROR, $line) === 1
                && preg_match(self::CLIENT_CODE_PATH, $line, $found) === 1) {
                return sprintf(
                    'The %s "%s" caused an error. Fix or remove it, then try again.',
                    $found[1] === 'themes' ? 'theme' : 'plugin',
                    $found[2],
                );
            }
        }

        return null;
    }

    /** The sentence of the first {@see self::FRIENDLY_PATTERNS} entry the message matches. */
    private static function knownPattern(string $message): ?string
    {
        foreach (self::FRIENDLY_PATTERNS as $pattern => $friendly) {
            if (preg_match($pattern, $message) === 1) {
                return $friendly;
            }
        }

        return null;
    }

    /**
     * The Engine's refusal of an SQL import MySQL applied only in part (`MySQL rejected N statement(s) in <file>, so
     * it was not fully imported and the database may hold part of it:` and mysql's own error lines). The count, the
     * warning and each error line (statement line and MySQL's reason) stay; the file's home paths go.
     */
    private static function partialImport(string $message): ?string
    {
        if (preg_match('/^MySQL rejected (\d+) statement\(s\) in .+?, so it was not fully imported and the database may hold part of it:(.*)$/s', $message, $found) !== 1) {
            return null;
        }

        $lines = [];
        foreach (preg_split('/\R/u', $found[2]) ?: [] as $line) {
            $line = trim((string) preg_replace("/ in file: '[^']*'/", '', $line));
            if ($line !== '') {
                $lines[] = self::redact($line);
            }
        }

        return sprintf('MySQL rejected %s statement(s) in the SQL file, so it was not fully imported and the database may hold part of it.', $found[1])
            .($lines === [] ? '' : "\n".implode("\n", $lines));
    }

    /** What the Engine's SQL pre-check says a file is that is not a SQL dump (Engine `Database::refuseNonSqlCode`). */
    private const string SQL_FILE_REASONS = 'could not be read'
        .'|is gzip-compressed: unpack it \\(gunzip\\) and import the \\.sql file inside'
        .'|is a compressed archive \\(zip, bzip2 or xz\\): unpack it and import the \\.sql file inside'
        .'|is UTF-16 text: save it as UTF-8 and import it again'
        .'|holds binary data, not SQL text: export the database as a \\.sql dump and import that'
        .'|does not start with a SQL statement \\(such as SET, CREATE, DROP or INSERT\\), so it is not a SQL dump';

    /**
     * The Engine's refusal of a file that is not a SQL dump, checked before
     * anything is imported (`<file> <what it is>, so it was not imported and
     * the database is unchanged.`): what to do stays, the file's home path goes.
     */
    private static function refusedSqlFile(string $message): ?string
    {
        $pattern = '/^(?:Error: )?.+? ('.self::SQL_FILE_REASONS.'), so it was not imported and the database is unchanged\.$/s';
        if (preg_match($pattern, $message, $found) !== 1) {
            return null;
        }

        return 'The SQL file '.$found[1].', so it was not imported and the database is unchanged.';
    }

    /**
     * The sentence for a `webserver_config_rejected` refusal: nginx's line, which
     * the Engine appends after "nginx said: " when it stopped at this change's own
     * file, is what the customer can act on (a broken certificate, a bad
     * directive), with its server paths redacted. Without it, the plain sentence.
     */
    public static function webserverRejected(string $message): string
    {
        $said = preg_match('/\bnginx said:\s*(.+)$/s', $message, $found) === 1 ? trim(self::redact($found[1])) : '';

        return $said === ''
            ? self::WEBSERVER_REJECTED.', so the change was not applied.'
            : self::WEBSERVER_REJECTED.': '.$said;
    }

    /**
     * The sentence for what an Engine refuses because of PostgreSQL databases
     * ({@see PgsqlRefusal}), as a restore, a template save or a copy reads it;
     * null for any other code. A caller that installs a template words a
     * refused restore or copy as {@see self::PGSQL_TEMPLATE} itself.
     */
    public static function pgsql(?string $code): ?string
    {
        return PgsqlRefusal::is($code) ? self::FRIENDLY_CODES[(string) $code] : null;
    }

    /**
     * The text a notification or a stored import detail carries: the friendly
     * sentence for a known refusal (the original is logged once, as sanitize()
     * does for a hidden text), otherwise the sanitised Engine text.
     */
    public static function present(string $message): string
    {
        $friendly = self::friendly($message);
        if ($friendly === null) {
            return self::sanitize($message);
        }

        Log::warning('Engine text hidden from the Client Area.', ['message' => $message]);

        return $friendly;
    }

    /**
     * The user-safe message for a known Engine `problems[].code`, or null when
     * the refusal carries no code we recognise (the caller falls back to the
     * redaction rules). The Engine renders `problems` beside `errors`
     * (`core/app/Exceptions/Handler.php:186`).
     */
    public static function problemMessage(mixed $problems): ?string
    {
        foreach (Payload::objects($problems) as $problem) {
            $code = Payload::nullableString($problem['code'] ?? null);
            if ($code !== null && isset(self::PROBLEM_MESSAGES[$code])) {
                return self::PROBLEM_MESSAGES[$code];
            }
        }

        return null;
    }

    /**
     * An Engine path (`/api/…`, `api/projects/…`), an HTTP method with a URI
     * (`GET /tasks/48`), a task id (`task 55`), an absolute home path
     * (`/home/<u>/…`) or an absolute Engine/system path (`/var/lib/panelalpha/…`,
     * the archive stage) must stay out of the Client Area. A caller instruction
     * ("Create the project with `template: dind`") does too.
     */
    public static function leaksInternals(string $message): bool
    {
        return (bool) preg_match(
            '#(?:/api/|api/projects/|/tasks/\d+|\b(?:GET|POST|PUT|PATCH|DELETE)\s+/|\btask\s+\d+\b|/home/|(?:^|[\s"\'\[(])/(?:var|usr|opt|srv|etc|root|run|proc|sys)/|\btemplate:\s*dind\b|\bCreate the project with\b)#i',
            $message,
        );
    }

    /**
     * A server's failure text as the Client Area shows it: what a hosting
     * server words for its own administrator (an edition's control panel: its
     * internal error ids, the login the panel uses on it) reads as the client
     * can act on it ({@see ServerTextForClients}). An Admin API request keeps
     * the text as it is: the admin reads the server's own words, and so do
     * the admin notifications and the logs, which never call this. A backup
     * store's failure is worded here, for every edition whose client is not
     * the operator ({@see showsBackupStore()}).
     */
    public static function forClient(string $text): string
    {
        if (trim($text) === '' || self::adminRequest()) {
            return $text;
        }
        $text = self::showsBackupStore() ? $text : self::withoutBackupStore($text);

        $container = Container::getInstance();
        if (! $container->bound(ServerTextForClients::class)) {
            return $text;
        }

        /** @var mixed $reasons */
        $reasons = $container->make(ServerTextForClients::class);

        return $reasons instanceof ServerTextForClients ? $reasons->forClient(self::utf8($text)) : $text;
    }

    /**
     * Each text of the list {@see forClient()}, in order; two texts that read
     * the same afterwards are kept once.
     *
     * @param  list<string>  $texts
     * @return list<string>
     */
    public static function allForClient(array $texts): array
    {
        return array_values(array_unique(array_map(self::forClient(...), $texts)));
    }

    /** Whether the reader set the backup store up: an administrator, or the one user of a Community panel. */
    public static function showsBackupStore(): bool
    {
        $container = Container::getInstance();
        $community = $container->bound(CommunityPanel::class) ? $container->make(CommunityPanel::class) : null;

        return self::adminRequest() || ($community instanceof CommunityPanel && $community->active());
    }

    /**
     * The lines of a task's log, their `log` as {@see forClient()} words it.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function logLinesForClient(array $lines): array
    {
        return array_map(static function (array $line): array {
            $log = Payload::nullableString($line['log'] ?? null);

            return $log === null ? $line : array_replace($line, ['log' => self::logLineForClient($log)]);
        }, $lines);
    }

    /** The Engine writes a backup's lines as JSON, whose `msg` is the text. */
    private static function logLineForClient(string $line): string
    {
        $entry = Payload::object(json_decode($line, true));
        $text = Payload::nullableString($entry['msg'] ?? null);
        if ($text === null) {
            return self::forClient($line);
        }
        $worded = self::forClient($text);

        return $worded === $text ? $line : (string) json_encode(array_replace($entry, ['msg' => $worded]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The text without the name of a backup container, up to the store's failure, which reads as its sentence ({@see BACKUP_STORE_FAILURES}). */
    private static function withoutBackupStore(string $text): string
    {
        // Engine: core/app/System/Project/Backup.php:136, core/app/Jobs/DeleteBackup.php:81, core/app/Lib/Project/ScheduledBackups.php:71.
        $text = preg_replace(['/\bBackup container \'[^\']*\'/', '/\b(?:the )?backup container \'[^\']*\'(?: \(\w+\))?/'], ['The backup storage', 'the backup storage'], $text) ?? $text;
        foreach (self::BACKUP_STORE_FAILURES as $pattern => $sentence) {
            $worded = preg_replace($pattern, $sentence, self::utf8($text), 1, $count);
            if ($count > 0 && is_string($worded)) {
                return $worded;
            }
        }

        return $text;
    }

    /** The current HTTP request is one of the Admin API (`/api/admin/…`). */
    private static function adminRequest(): bool
    {
        $container = Container::getInstance();
        if (! $container->bound('request')) {
            return false;
        }
        /** @var mixed $request */
        $request = $container->make('request');

        return $request instanceof Request && $request->is('api/admin', 'api/admin/*');
    }

    /**
     * The text with every invalid UTF-8 sequence replaced: one bad byte would
     * make the whole response or queued notification that carries it
     * impossible to encode as JSON.
     */
    public static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    /**
     * Redact the internal fragments of a message and log the full message for
     * operators. Idempotent: the placeholders name nothing internal. Used by the
     * deploy watcher, the notifier and the auto-deploy import, where the Engine's
     * message is stored or sent rather than thrown.
     */
    public static function sanitize(string $message): string
    {
        $message = self::utf8($message);
        if (! self::leaksInternals($message)) {
            return $message;
        }

        Log::warning('Engine text hidden from the Client Area.', ['message' => $message]);

        return self::redact($message);
    }

    /**
     * Redact the internal fragments of a message without logging it. For reads
     * that repeat on a timer, such as the Community task list's poll, where
     * sanitize() would log the same message on every request.
     */
    public static function redact(string $message): string
    {
        $message = self::utf8($message);
        if (! self::leaksInternals($message)) {
            return $message;
        }

        $redacted = $message;

        // A caller instruction ("Create the project with `template: dind` to
        // deploy it from git.") is a whole sentence, not a fragment: drop it so
        // the reason that precedes it survives.
        $redacted = (string) preg_replace('#\s*Create the project with[^.]*\.?#i', '', $redacted);
        // A bare `template: dind` that did not sit in that sentence.
        $redacted = (string) preg_replace('#\btemplate:\s*dind\b#i', '[project template]', $redacted);
        // "Follow it with GET /tasks/48".
        $redacted = (string) preg_replace('#\b(?:GET|POST|PUT|PATCH|DELETE)\s+/\S+#i', self::REDACTED_REQUEST, $redacted);
        // "/tasks/48" and "task 55".
        $redacted = (string) preg_replace('#/tasks/\d+#i', self::REDACTED_TASK, $redacted);
        $redacted = (string) preg_replace('#\btask\s+\d+\b#i', 'task '.self::REDACTED_TASK, $redacted);
        // Engine API paths: "/api/…" and "api/projects/…".
        $redacted = (string) preg_replace('#(?:/api/|api/projects/)\S*#i', self::REDACTED_ENDPOINT, $redacted);
        // Three Engine sentences name a path where a placeholder reads as a
        // stray token ("348M free on [path], below the 3G", "through socket
        // '[path]'", "WordPress core is already present in [path]"): the
        // path goes with the words that introduce it, so the sentence still
        // reads.
        $redacted = (string) preg_replace('#\bfree on /(?:home|var|usr|opt|srv|etc|root|run|proc|sys)/[^\s"\',;:)\]]*#', 'free', $redacted);
        $redacted = (string) preg_replace('#\s+through socket ([\'"])/(?:home|var|usr|opt|srv|etc|root|run|proc|sys)/[^\'"]*\1#', '', $redacted);
        $redacted = (string) preg_replace('#\balready present in /(?:home|var|usr|opt|srv|etc|root|run|proc|sys)/[^\s"\',;:)\]]*#', 'already present in this project', $redacted);
        // Absolute home and system paths, up to the end of the path token. The
        // `^` branch catches a message that starts with the path; the lookbehind
        // still keeps a path inside a URL (e.g. `https://host/home/…`) intact.
        $redacted = (string) preg_replace(
            '#(?:^|(?<=[\s"\'\[(]))/(?:home|var|usr|opt|srv|etc|root|run|proc|sys)/[^\s"\',;:)\]]*#',
            self::REDACTED_PATH,
            $redacted,
        );

        return $redacted;
    }
}

<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationProvisioner;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Events\ImportStatusChanged;
use PanelAlpha\ClientArea\Hosting\DomainValidation;
use PanelAlpha\ClientArea\Hosting\HostGuard;
use PanelAlpha\ClientArea\Jobs\WordPress\StartWordPressImportJob;
use PanelAlpha\ClientArea\Jobs\WordPress\WatchWordPressImportJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressImport;
use PanelAlpha\ClientArea\Provisioning\ProvisionRequest;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\WordPressMigrationsApi;
use PanelAlpha\EngineClient\Contracts\EngineResolver;
use PanelAlpha\EngineClient\EngineClient;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * WordPress site import into a classic project (Engine 2.2.0 and later; the old
 * panel's methods except FTP). The Engine does the import (`/wordpress/migrations`); the panel keeps
 * the old Client Area flow (`OnboardingModalWrapper.vue:1680-1830`):
 *
 * 1. `test-wordpress-url` – the address step ({@see WordPressUrlProbe}). It
 *    asks the Engine nothing: the Engine checks a site only by logging into
 *    its wp-admin, which needs the login the next step asks for; the panel
 *    opens the address once, anonymously, and looks for WordPress there;
 * 2. `test-wordpress-connection` – the Engine test with the old site's
 *    wp-admin login (`wp_admin`), the only method: the Engine logs in, and for
 *    the import installs PanelAlpha Migrator there itself, runs the transfer
 *    and removes the copy it installed. The user installs nothing by hand,
 *    whichever Engine runs it (an Engine without
 *    `wordpress_migration_directory_plugin` uses its older plugin the same
 *    way). `not_wordpress`, `unreachable` and the like are told here;
 * 3. `domain` – the classic project on the site's own domain (the URL's host
 *    without `www.`, the Engine's `MigrationTargetResolver::defaultDomain`),
 *    created like the onboarding domain step;
 * 4. `import` – records the start and queues {@see StartWordPressImportJob},
 *    which waits for the project's create task and starts the Engine import
 *    into that project (`project`; the site keeps its domain and URLs).
 */
final class WordPressImportService
{
    /** FTP, FTPS and SFTP sources come later. */
    public const string FTP_NOT_AVAILABLE = 'Importing over FTP is not available. Use your WordPress admin login.';

    /** Old `api/messages.cannot_connect_to_wordpress`, without its "install the plugin manually". */
    public const string CANNOT_CONNECT = 'Cannot connect to WordPress. Please verify the URL or admin credentials.';

    /** Old `api/messages.cannot_connect_to_wordpress_using_admin_credentials`, without its "install the plugin manually". */
    public const string ADMIN_LOGIN_BLOCKED = 'Using your WordPress admin credentials will not work (probably due to Cloudflare/firewall/WAF restrictions). Allow the login to your WordPress admin from this server and try again.';

    /**
     * The translation key of the Engine's `plugin_outdated`: the old site
     * still runs the retired `wordpress-migrator` plugin, which the Engine no
     * longer works with and does not remove itself.
     */
    public const string PLUGIN_OUTDATED = 'client-area::general.wordpress_import_plugin_outdated';

    /**
     * A start recorded with the retired manual plugin method: no Engine takes
     * it any more, so a quick-retry fails it instead of sending it.
     */
    public const string MANUAL_RETIRED = 'This import used the manual plugin method, which is no longer available. Import the site again with your WordPress admin login.';

    /** Old `api/custom_validation.cannot_generate_subdomain_for_instance`. */
    public const string NO_DOMAIN_FOR_IP = 'Cannot generate subdomain for imported instance';

    /**
     * The Engine's `domain_taken` speaks to an API caller ("Send another
     * `domain`"); the CA's import has no domain field, so the user is told why.
     */
    public const string DOMAIN_TAKEN = "This site's domain is already used by a project on this server.";

    public const string NOT_CLASSIC = 'A WordPress site is imported into a PHP hosting project; this project runs in its own containers.';

    public const string ALREADY_IMPORTING = 'A site is already imported or being imported into this project.';

    /** Old `api/custom_validation.cannot_retry_installation`. */
    public const string CANNOT_RETRY = 'Cannot retry installation on this instance.';

    public function __construct(
        private readonly EngineResolver $engines,
        private readonly ApplicationRepository $applications,
        private readonly ApplicationProvisioner $provisioner,
        private readonly DomainValidation $validation,
    ) {}

    /**
     * Old `testWordpressConnection` answer `{success, import_details,
     * error_type, message}`, plus `reason`: the Engine's `error_type` of a
     * failed test (`plugin_outdated`, `login_failed`, …), so a client can
     * word it itself. `import_details` echoes the request but never the
     * password, with the site's own `url` and `login_url` from the Engine,
     * and the CA sends it back to `import/import`.
     *
     * @param  array<string, mixed>  $params  the validated ImportConnectionRequest
     * @return array{success: bool, import_details: array<string, mixed>, error_type: string|null, message: string|null, reason: string|null}
     */
    public function testConnection(array $params): array
    {
        self::assertNotFtp($params);

        $response = ['success' => false, 'import_details' => self::echoedDetails($params), 'error_type' => null, 'message' => null, 'reason' => null];

        $answer = $this->engineTest($params);
        if (($answer['ok'] ?? null) !== true) {
            [$type, $message] = $this->failure($answer);

            return ['error_type' => $type, 'message' => $message, 'reason' => Payload::nullableString($answer['error_type'] ?? null)] + $response;
        }

        $response['import_details']['url'] = Payload::nullableString($answer['url'] ?? null) ?? Payload::string($params['url'] ?? '');
        $response['import_details']['login_url'] = Payload::nullableString($answer['login_url'] ?? null);
        $response['success'] = true;

        return $response;
    }

    /**
     * The request as `import_details`: the password the client just sent is
     * never echoed back (it would end up in devtools, logs and error
     * reports). The import always signs in as the admin.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function echoedDetails(array $params): array
    {
        unset($params['password']);

        return ['using_admin_login_credentials' => true] + $params;
    }

    /**
     * The import's domain step (old `createDomain`): the classic project on the
     * site's own domain.
     *
     * @throws ValidationException an IP source, a domain in use
     */
    public function createDomain(Authenticatable $user, int $serviceId, string $url): Application
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[].'));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            throw ValidationException::withMessages([self::NO_DOMAIN_FOR_IP]);
        }
        $domain = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        $this->validation->assertAvailable($user, $domain);
        $service = app(ServiceDirectory::class)->findForUser($user, $serviceId);
        if ($service !== null) {
            app(PlanDomainGuard::class)->assertAllows($service, $domain);
            app(PlanDomainGuard::class)->assertZoneFree($service, $domain);
        }

        return $this->provisioner->provision($user, new ProvisionRequest(
            domain: $domain,
            serviceId: $serviceId,
        ))->application;
    }

    /**
     * Old `importWordpress`: record the import and queue its start.
     *
     * @param  array<string, mixed>  $params  the validated ImportStartRequest
     *
     * @throws ValidationException
     */
    public function start(Authenticatable $user, array $params): Application
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        self::assertNotFtp($params);

        $application = $this->applications->findForUser($user, Payload::int($params['domain_id'] ?? null) ?? 0);
        if ($application->isContainer()) {
            throw ValidationException::withMessages([self::NOT_CLASSIC]);
        }
        if ($application->wordpressImport !== null || $application->wordpressInstall !== null) {
            throw ValidationException::withMessages([self::ALREADY_IMPORTING]);
        }
        $this->assertEngineTakesSource($params);

        $this->record($application, Payload::string($params['url'] ?? ''), $this->sourceBody($params));

        return $application;
    }

    /**
     * Record an import into a classic project and queue its start – the
     * Client Area's import and the Admin Area's bulk import.
     *
     * @param  array<string, string>  $source  the Engine start body without `project`
     */
    public function record(Application $application, string $url, array $source): void
    {
        try {
            WordPressImport::query()->create([
                'application_id' => $application->id,
                'method' => WordPressImport::METHOD_WP_ADMIN,
                'source_url' => $url,
                'status' => WordPressImport::STARTING,
                'source' => $source,
            ]);
        } catch (UniqueConstraintViolationException) {
            // A parallel start recorded its import after this one's check: the
            // one import per project the table allows is that one.
            throw ValidationException::withMessages([self::ALREADY_IMPORTING]);
        }
        // The old import named the project after the source host.
        $host = Payload::nullableString(parse_url($url, PHP_URL_HOST));
        if ($host !== null && $host !== '') {
            $application->forceFill(['site_name' => $host])->save();
        }
        $application->unsetRelation('wordpressImport');

        StartWordPressImportJob::dispatch($application->id);
    }

    /**
     * The wp-admin start body for a source (the Admin Area's bulk import).
     *
     * @return array<string, string>
     */
    public function adminSource(string $url, string $username, string $password, ?string $loginUrl = null): array
    {
        return $this->sourceBody([
            'url' => $url,
            'login_url' => $loginUrl,
            'username' => $username,
            'password' => $password,
        ]);
    }

    /**
     * The Engine connection test of a wp-admin source (the bulk import's
     * check): whether it passed, the site's own URL, else the reason in the old texts.
     *
     * @param  array<string, string>  $source  from {@see adminSource()}
     * @return array{ok: bool, url: string|null, error: string|null}
     */
    public function checkAdminSource(array $source): array
    {
        $answer = $this->api()->test($source);
        if (($answer['ok'] ?? null) === true) {
            return ['ok' => true, 'url' => Payload::nullableString($answer['url'] ?? null), 'error' => null];
        }

        return ['ok' => false, 'url' => null, 'error' => $this->failure($answer)[1]];
    }

    /**
     * Stop an unfinished import on the Engine (the Admin Area's "stop"): the
     * Engine removes what it imported and its preview. Best effort; false when
     * there is nothing to cancel.
     */
    public function cancel(Application $application): bool
    {
        $import = $application->wordpressImport;
        if ($import === null || $import->engine_migration_id === null || ! $import->isUnfinished()) {
            return false;
        }

        try {
            $answer = (new WordPressMigrationsApi($application->engine()))->cancel($import->engine_migration_id);
        } catch (EngineException $e) {
            report($e);

            return false;
        }
        $import->update([
            'status' => Payload::nullableString($answer['status'] ?? null) ?? WordPressImport::CANCELLING,
            'engine_status' => $answer,
        ]);

        return true;
    }

    /**
     * Old `quickRetryImportWordpress`: resume a failed (or dead) import on the
     * Engine, or start one the Engine refused again. False when there is
     * nothing to retry.
     */
    public function retry(Application $application): bool
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        $import = $application->wordpressImport;
        if ($import === null) {
            return false;
        }

        if ($import->engine_migration_id === null) {
            if ($import->status !== WordPressImport::FAILED || $import->source === null) {
                return false;
            }
            $import->update(['status' => WordPressImport::STARTING, 'error' => null]);
            StartWordPressImportJob::dispatch($application->id);

            return true;
        }

        if ($import->status !== WordPressImport::FAILED && ! $import->isStale()) {
            return false;
        }

        try {
            $answer = (new WordPressMigrationsApi($application->engine()))->resume($import->engine_migration_id);
        } catch (EngineRequestException $e) {
            if ($e->engineStatus === 409) {
                return false;
            }

            throw $e;
        }

        $import->update([
            'status' => Payload::nullableString($answer['status'] ?? null) ?? WordPressImport::PENDING,
            'engine_status' => $answer,
            'error' => null,
        ]);
        ImportStatusChanged::forEveryone($application->refresh());
        WatchWordPressImportJob::dispatch($application->id);

        return true;
    }

    /**
     * Before the project is deleted: an unfinished import is cancelled (the
     * Engine removes what it imported and its preview), an ended one's record
     * is deleted (it would keep the Engine's DNS-switch check visiting a gone
     * project). Best effort – the project delete goes on either way.
     */
    public function forget(Application $application): void
    {
        $import = $application->wordpressImport;
        if ($import === null || $import->engine_migration_id === null) {
            return;
        }

        $api = new WordPressMigrationsApi($application->engine());
        try {
            if ($import->isUnfinished()) {
                $api->cancel($import->engine_migration_id);
            } else {
                $api->delete($import->engine_migration_id);
            }
        } catch (EngineException $e) {
            report($e);
        }
    }

    /**
     * The queued start would meet the Engine's refusal of a source address
     * after a 201, so an address the panel's own guard would not contact is
     * put to the Engine's test first: its refusal (the Engine's words, on
     * `ip_address` or `url`) answers now, and an Engine that allows private
     * egress takes a LAN source. A public source starts unasked.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws EngineValidationException the Engine refuses the source address
     */
    private function assertEngineTakesSource(array $params): void
    {
        $ip = Payload::nullableString($params['ip_address'] ?? null);
        $host = $ip !== null && $ip !== '' ? $ip : (string) parse_url(Payload::string($params['url'] ?? ''), PHP_URL_HOST);
        if ($host !== '' && app(HostGuard::class)->allows(trim($host, '[]'))) {
            return;
        }

        $this->engineTest($params);
    }

    /**
     * Whether the Engine's egress policy takes a source the panel's guard
     * refuses. Sent without the wp-admin login, the test only validates the
     * body and never contacts the site: a 422 naming neither `url` nor
     * `source_ip` is a yes.
     */
    public function engineTakesSourceAddress(string $url, ?string $sourceIp): bool
    {
        $body = ['url' => $url, 'method' => WordPressImport::METHOD_WP_ADMIN];
        if ($sourceIp !== null && $sourceIp !== '') {
            $body['source_ip'] = $sourceIp;
        }

        try {
            $this->api()->test($body);
        } catch (EngineValidationException $e) {
            return array_intersect(array_keys($e->errors), ['url', 'source_ip', 'engine']) === [];
        } catch (EngineException) {
            return false;
        }

        return false;
    }

    /**
     * The Engine's source test; its refusal of `source_ip` names the field the
     * caller sent, `ip_address`.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws EngineValidationException
     */
    private function engineTest(array $params): array
    {
        try {
            return $this->api()->test($this->sourceBody($params));
        } catch (EngineValidationException $e) {
            throw $e->withFieldsRenamed(static fn (string $field): string => $field === 'source_ip' ? 'ip_address' : $field);
        }
    }

    /**
     * The Engine's test and start body: always the wp-admin method, the only
     * one the import has (`using_admin_login_credentials` is accepted and
     * changes nothing).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    private function sourceBody(array $params): array
    {
        $body = ['url' => Payload::string($params['url'] ?? '')];
        $ip = Payload::nullableString($params['ip_address'] ?? null);
        if ($ip !== null && $ip !== '') {
            $body['source_ip'] = $ip;
        }

        $body['method'] = WordPressImport::METHOD_WP_ADMIN;
        // The CA pre-fills the field with a bare `https://`; only a usable URL
        // narrows the Engine's login page search.
        $loginUrl = Payload::nullableString($params['login_url'] ?? null);
        if ($loginUrl !== null && filter_var($loginUrl, FILTER_VALIDATE_URL) !== false) {
            $body['login_url'] = $loginUrl;
        }
        $body['username'] = Payload::string($params['username'] ?? '');
        $body['password'] = Payload::string($params['password'] ?? '');

        return $body;
    }

    /**
     * The CA's `error_type` and text for a failed test. Every failure is an
     * `error`: `connection_error` would make the CA switch to the retired
     * manual plugin.
     *
     * @param  array<string, mixed>  $answer
     * @return array{0: string, 1: string}
     */
    private function failure(array $answer): array
    {
        return ['error', match (Payload::nullableString($answer['error_type'] ?? null)) {
            // The target checks run after the source was found.
            'domain_taken' => self::DOMAIN_TAKEN,
            'domain_required' => self::NO_DOMAIN_FOR_IP,
            'cloudflare' => self::ADMIN_LOGIN_BLOCKED,
            'login_failed' => self::CANNOT_CONNECT,
            'plugin_outdated' => Payload::string(trans(self::PLUGIN_OUTDATED)),
            default => $this->answerMessage($answer, self::CANNOT_CONNECT),
        }];
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function answerMessage(array $answer, string $fallback): string
    {
        $message = Payload::nullableString($answer['message'] ?? null);

        return $message === null || $message === '' ? $fallback : $message;
    }

    /**
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private static function assertNotFtp(array $params): void
    {
        if (($params['type'] ?? null) === 'ftp') {
            throw ValidationException::withMessages([self::FTP_NOT_AVAILABLE]);
        }
    }

    private function api(): WordPressMigrationsApi
    {
        return new WordPressMigrationsApi($this->engine());
    }

    private function engine(): EngineClient
    {
        return $this->engines->forEngine($this->engines->defaultEngineId());
    }
}

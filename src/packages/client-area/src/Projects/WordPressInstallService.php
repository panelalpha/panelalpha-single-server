<?php

namespace PanelAlpha\ClientArea\Projects;

use PanelAlpha\ClientArea\Support\DemoMode;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\OnboardingTemplate;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\ServiceOnboarding;
use PanelAlpha\ClientArea\Contracts\WordPressInstallDefaults;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallFromTemplateJob;
use PanelAlpha\ClientArea\Jobs\WordPress\InstallWordPressJob;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Onboarding\WordPressVersionPhpGuard;
use PanelAlpha\ClientArea\Provisioning\TemplateSource;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\ProjectName;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * "Install WordPress" on classic PHP hosting (`wp/core/download`): the CA's
 * domain step created the classic project, this records the install form and
 * queues {@see InstallWordPressJob}. The 1.x defaults: https, no subdirectory,
 * `wp_` prefix, `admin`, the user's email and a generated password; the site
 * name defaults to the domain.
 *
 * An install from a project template ({@see OnboardingTemplate}) gets a copy
 * of the template instead ({@see InstallFromTemplateJob}); a template that
 * cannot be copied into the project refuses the install, never becomes a clean
 * WordPress. A template in the template store ({@see TemplateSource}) is
 * restored by the project's own Engine.
 *
 * Either way the form's administrator goes to the template's user with that
 * e-mail, else with that login, else to a new administrator
 * ({@see TemplateAdministrator} for a frozen copy).
 */
final class WordPressInstallService
{
    public const NOT_CLASSIC = 'WordPress is installed on a PHP hosting project; this project runs in its own containers.';

    public const ALREADY_INSTALLING = 'WordPress is already installed or being installed on this project.';

    public const NO_ADMIN_EMAIL = 'The WordPress administrator email is required.';

    /**
     * An administrator login WordPress keeps as typed: `sanitize_user()` strict
     * strips other characters, trims and joins runs of spaces, and a login
     * without a letter, digit or underscore leaves an empty nicename, so
     * `wp_insert_user()` creates no administrator. The Engine takes the same
     * characters for a site made from a template in the template store.
     */
    public const string TEMPLATE_ADMIN_USER = '/^(?=.*[A-Za-z0-9_])(?! )(?!.* $)(?!.*  )[A-Za-z0-9 _.@-]{1,60}$/';

    public const string TEMPLATE_ADMIN_USER_REFUSED = 'The administrator username needs a letter, a digit or an underscore, and may hold letters, digits, single spaces and the characters _ . @ - only, 60 at most.';

    /** The Engine's `ValidatesMysqlName` message (core/app/Http/Requests/Concerns/ValidatesMysqlName.php:23). */
    public const DB_NAME_INVALID = 'Database name must start with a letter, underscore or hyphen and can only contain letters, numbers, underscores and hyphens.';

    /** The Engine's prefixed-length refusal (core/app/Http/Controllers/User/Mysql/DatabaseController.php:156). */
    public const DB_NAME_TOO_LONG = 'Database name with prefix exceeds 64 characters (MySQL limit).';

    public const NO_CLONE = 'Not available on PanelAlpha Engine: a new site cannot be cloned from another project during onboarding.';

    /** The create names another project's `domain_id` (its domain is already in use), never one it made itself. */
    public const NO_PROJECT = 'The project for this domain was not found. Add the domain again to create it.';

    public const NOT_NEW_SITE = 'This project was not created for this install. Create a new site to install WordPress.';

    /** One install start per project at a time ({@see start()}). */
    public const string START_LOCK = 'client-area:wordpress-install:start:';

    /** Outlasts a start: it writes rows and may read the template's Engine. */
    private const int START_LOCK_SECONDS = 60;

    public function __construct(
        private readonly ApplicationRepository $applications,
        private readonly ServiceDirectory $services,
        private readonly ServiceOnboarding $onboarding,
        private readonly InstallTemplates $templates,
        private readonly WordPressInstallDefaults $defaults,
        private readonly WordPressVersionPhpGuard $phpGuard,
        private readonly UntouchedOnboardingProject $untouched,
    ) {}

    /**
     * @param  array<string, mixed>  $params  the validated InstallWordPressRequest
     * @param  string|null  $siteName  the site's name where the panel, not a user, starts the install
     *
     * @throws ValidationException a container project, a project this install did not create, an install already running or done,
     *                             no admin email
     */
    public function start(Authenticatable $user, array $params, ?string $siteName = null): Application
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        // The domain step answered with this id; a project it no longer
        // finds is told as such, not as a bare 404.
        try {
            $application = $this->applications->findForUser($user, Payload::int($params['domain_id'] ?? null) ?? 0);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages(['domain_id' => [self::NO_PROJECT]]);
        }

        // The "already installing" check below reads the install row before
        // this start writes it, so one start per project at a time: a second
        // one while the first holds the lock is refused like a later one, and
        // the holder re-reads the project first.
        $lock = Cache::lock(self::START_LOCK.$application->id, self::START_LOCK_SECONDS);
        if (! $lock->get()) {
            throw ValidationException::withMessages([self::ALREADY_INSTALLING]);
        }

        try {
            $this->refuseStart($application->refresh());

            return $this->startOrRecordRefusal($user, $application, $params, $siteName);
        } finally {
            $lock->release();
        }
    }

    /**
     * A form refused before {@see start()} saw it leaves the domain step's
     * project like one {@see start()} refuses. Any other project, and one
     * whose install starts right now, is left alone.
     */
    public function recordRefusedForm(Authenticatable $user, ?int $domainId, ValidationException $refusal): void
    {
        if ($domainId === null) {
            return;
        }
        $lock = Cache::lock(self::START_LOCK.$domainId, self::START_LOCK_SECONDS);
        if (! $lock->get()) {
            return;
        }

        try {
            $application = $this->applications->findForUser($user, $domainId);
            $this->refuseStart($application);
            RefusedInstall::record($application, $refusal);
        } catch (ModelNotFoundException|ValidationException) {
            return;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function startOrRecordRefusal(Authenticatable $user, Application $application, array $params, ?string $siteName): Application
    {
        try {
            return $this->startLocked($user, $application, $params, $siteName);
        } catch (ValidationException|EngineException|EngineValidationException $e) {
            RefusedInstall::record($application, $e);

            throw $e;
        }
    }

    /**
     * {@see start()} under the project's start lock.
     *
     * @param  array<string, mixed>  $params
     */
    private function startLocked(Authenticatable $user, Application $application, array $params, ?string $siteName): Application
    {
        $existing = $application->wordpressInstall;
        $service = $this->services->ofApplication($application);
        $this->assertInstallType($service, Payload::nullableString($params['install_type'] ?? null));

        $title = $this->siteTitle($user, $service, $application, $params, $siteName);
        $admin = self::admin($user, $params);
        $values = $this->installValues($service, $user, $params);

        $template = $this->templates->forProject($application, $service, $params);
        if ($template !== null) {
            return $this->startFromAnyTemplate($application, $template, $params, $title, $values['language'], $admin);
        }

        $this->phpGuard->assertRunsOnProjectPhp($application, $values['version']);
        // A failed run may have left a database and user the Engine has not dropped yet.
        $install = $this->installParams($application, $service, $params, $title, $values, $admin)
            + array_intersect_key($existing->params ?? [], array_flip([InstallWordPressJob::CREATED, InstallWordPressJob::TO_DROP]));

        return $this->queueInstall($application, $install, $title);
    }

    /**
     * The plan's language and version where it decides them, and the plan's
     * default theme over the form's.
     *
     * @param  array<string, mixed>  $params
     * @return array{language: string|null, version: string|null, theme: string|null}
     */
    private function installValues(HostingService $service, Authenticatable $user, array $params): array
    {
        return $this->defaults->resolve($service, $user, [
            'language' => Payload::nullableString($params['language'] ?? null),
            'version' => Payload::nullableString($params['version'] ?? null),
            'theme' => Payload::nullableString($params['theme'] ?? null),
        ]);
    }

    /**
     * Only the project the domain step created for this install is a target
     * ({@see UntouchedOnboardingProject::isNewSite()}). Any other project the caller names - its domain is
     * another site - is refused, as is one whose install runs or finished.
     *
     * @throws ValidationException
     */
    private function refuseStart(Application $application): void
    {
        if ($application->isContainer()) {
            throw ValidationException::withMessages([self::NOT_CLASSIC]);
        }
        $existing = $application->wordpressInstall;
        if ($existing !== null && $existing->status !== WordPressInstall::FAILED) {
            throw ValidationException::withMessages([self::ALREADY_INSTALLING]);
        }
        if (! $this->untouched->isNewSite($application)) {
            throw ValidationException::withMessages([self::NOT_NEW_SITE]);
        }
    }

    /**
     * The plan names the site; the default is the domain.
     *
     * @param  array<string, mixed>  $params
     */
    private function siteTitle(Authenticatable $user, HostingService $service, Application $application, array $params, ?string $siteName): string
    {
        $title = $siteName ?? $this->onboarding->siteName($service, Payload::nullableString($params['name'] ?? null), $this->siteNames($user));

        return $title === null || trim($title) === '' ? (string) $application->domain : trim($title);
    }

    /**
     * The site's administrator: the form's, or `admin` with the user's e-mail
     * and a generated password, kept as WordPress's sign-in checks it.
     *
     * @param  array<string, mixed>  $params
     * @return array{admin_user: string, admin_email: string, admin_password: string}
     *
     * @throws ValidationException no admin e-mail
     */
    private static function admin(Authenticatable $user, array $params): array
    {
        $email = Payload::nullableString($params['admin_email'] ?? null) ?? Payload::nullableString(data_get($user, 'email'));
        if ($email === null || $email === '') {
            throw ValidationException::withMessages(['admin_email' => [self::NO_ADMIN_EMAIL]]);
        }

        return [
            'admin_user' => self::filled($params['admin_username'] ?? null, 'admin'),
            'admin_email' => self::wordpressEmail($email),
            'admin_password' => WordPressPassword::asSignInChecksIt(self::filled($params['admin_password'] ?? null, Str::password(16, symbols: false))),
        ];
    }

    /**
     * The site address: the form's protocol (https by default) and the
     * project's domain.
     *
     * @param  array<string, mixed>  $params
     */
    private static function siteUrl(Application $application, array $params): string
    {
        return (Payload::nullableString($params['protocol'] ?? null) ?? 'https://').$application->domain;
    }

    /**
     * The description the user gave the AI site builders: kept for the paid
     * edition's onboarding solution, which builds the site from it.
     *
     * @param  array<string, mixed>  $params
     */
    private static function siteDescription(array $params): string
    {
        return Payload::string($params['site_description'] ?? null);
    }

    /**
     * A site made from a template project or a stored template.
     *
     * The Engine's own rule for the administrator of a site made from a
     * stored template is told on the form's field before anything is sent (a
     * plain install's login goes through WP-CLI and keeps its own).
     * Engine: core/app/Lib/Project/Create/CreateBody.php:399 (`source.wordpress.admin_user`)
     *
     * @param  array<string, mixed>  $params
     * @param  array{admin_user: string, admin_email: string, admin_password: string}  $admin
     *
     * @throws ValidationException
     */
    private function startFromAnyTemplate(Application $application, Application|TemplateSource $template, array $params, string $title, ?string $language, array $admin): Application
    {
        $url = self::siteUrl($application, $params);
        $locale = self::locale($language);
        if ($template instanceof Application) {
            return $this->startFromTemplate($application, $template, [
                'url' => $url,
                'title' => $title,
                'locale' => $locale,
                'site_description' => self::siteDescription($params),
            ] + self::chosenTemplate($params), $admin);
        }
        if (preg_match(self::TEMPLATE_ADMIN_USER, $admin['admin_user']) !== 1) {
            throw ValidationException::withMessages(['admin_username' => [self::TEMPLATE_ADMIN_USER_REFUSED]]);
        }

        return $this->startFromStoredTemplate($application, $template, [
            'url' => $url,
            'title' => $title,
            'locale' => $locale,
            'site_description' => self::siteDescription($params),
        ] + self::chosenTemplate($params), $admin);
    }

    /**
     * The template the form chose, for a retry; a plan's own template is the
     * plan's to name.
     *
     * @param  array<string, mixed>  $params
     * @return array{instance_template_id?: int}
     */
    private static function chosenTemplate(array $params): array
    {
        $templateId = Payload::int($params['instance_template_id'] ?? null);

        return ($params['install_type'] ?? null) === 'template' && $templateId !== null ? ['instance_template_id' => $templateId] : [];
    }

    /**
     * What {@see InstallWordPressJob} installs. The advanced form's database
     * name, when the plan's form offers it; otherwise the job generates one.
     *
     * @param  array<string, mixed>  $params
     * @param  array{language: string|null, version: string|null, theme: string|null}  $values
     * @param  array{admin_user: string, admin_email: string, admin_password: string}  $admin
     * @return array<string, mixed>
     */
    private function installParams(Application $application, HostingService $service, array $params, string $title, array $values, array $admin): array
    {
        $dir = trim(Payload::string($params['dir'] ?? ''), '/');
        $version = $values['version'];

        return [
            'url' => self::siteUrl($application, $params).($dir === '' ? '' : '/'.$dir),
            'title' => $title,
            ...$admin,
            'locale' => self::locale($values['language']),
            'version' => $version === null || $version === '' || $version === 'latest' ? null : $version,
            'dir' => $dir,
            'db_prefix' => self::filled($params['db_prefix'] ?? null, 'wp_'),
            'db_name' => $this->databaseName($application, $service, $params),
            'theme' => $values['theme'],
            'site_description' => self::siteDescription($params),
        ];
    }

    /**
     * Not active before WordPress answers: the account serves a placeholder
     * until the install ends, which settles the status again
     * (ApplicationSynchronizer::settleInstalled(); a failed one leaves it to
     * the next sync).
     *
     * @param  array<string, mixed>  $install
     */
    private function queueInstall(Application $application, array $install, string $title): Application
    {
        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::IN_PROGRESS, 'params' => $install, 'error' => null],
        );
        $application->forceFill(['site_name' => $title] + self::installingStatus($application))->save();
        $application->unsetRelation('wordpressInstall');

        InstallWordPressJob::dispatch($application->id);

        return $application;
    }

    /**
     * @return array{status?: string}
     */
    private static function installingStatus(Application $application): array
    {
        return $application->status === 'active' ? ['status' => 'pending'] : [];
    }

    /**
     * The address as WordPress takes it: `is_email()` accepts ASCII only, so
     * an IDN domain goes as punycode. A non-ASCII local part has no ASCII
     * form and would fail the install, so it is refused here.
     *
     * @throws ValidationException
     */
    private static function wordpressEmail(string $email): string
    {
        if (preg_match('/[^\x00-\x7F]/', $email) !== 1) {
            return $email;
        }
        $local = Str::beforeLast($email, '@');
        $domain = Str::afterLast($email, '@');
        $ascii = preg_match('/[^\x00-\x7F]/', $local) === 1 ? false : idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false) {
            throw ValidationException::withMessages(['admin_email' => [Payload::string(__('validation.email', ['attribute' => 'admin email']))]]);
        }

        return $local.'@'.$ascii;
    }

    /**
     * Whether {@see retry()} re-runs the project's install: it failed, it was
     * not refused ({@see RefusedInstall}), and it did not make a new project
     * from a template (the failed one is deleted and another is made).
     */
    public function retryable(Application $application): bool
    {
        $install = $application->wordpressInstall;

        return $install !== null
            && $install->status === WordPressInstall::FAILED
            && ! RefusedInstall::is($install)
            && ($install->params['new_project'] ?? false) !== true;
    }

    /**
     * Re-run a failed install with its recorded form: false when the project
     * has no failed WordPress install.
     */
    public function retry(Application $application): bool
    {
        // A demo panel makes, deploys or removes no project ({@see DemoMode}).
        DemoMode::refuse();
        if (! $this->retryable($application)) {
            return false;
        }
        $install = $application->wordpressInstall;
        if ($install === null) {
            return false;
        }

        // A retry asked for gets every run queued after a server that did not answer again.
        $params = $install->params;
        unset($params[InstallWordPressJob::SERVER_RETRIES], $params[InstallWordPressJob::ENGINE_UPDATE_RETRIES]);
        $params = $this->withCurrentTemplate($application, $params);
        $install->update(['status' => WordPressInstall::IN_PROGRESS, 'error' => null, 'params' => $params]);
        $application->forceFill(self::installingStatus($application))->save();
        // A failed copy left the project empty, so it is filled again.
        if (Payload::nullableString($install->params['template'] ?? null) !== null) {
            InstallFromTemplateJob::dispatch($application->id);
        } else {
            InstallWordPressJob::dispatch($application->id);
        }

        return true;
    }

    /**
     * A template refreshed after the install failed has a new copy and the
     * recorded one is deleted, so a retry asks for the template again. The
     * record stays where the edition names no template, or one of another type:
     * the recorded form then lacks its administrator.
     *
     * @param  array<string, mixed>  $params  the recorded form
     * @return array<string, mixed>
     *
     * @throws ValidationException the template is not available for this project
     */
    private function withCurrentTemplate(Application $application, array $params): array
    {
        if (Payload::nullableString($params['template'] ?? null) === null) {
            return $params;
        }
        $templateId = Payload::int($params['instance_template_id'] ?? null);
        $template = $this->templates->forProject($application, $this->services->ofApplication($application), [
            'install_type' => $templateId === null ? null : 'template',
            'instance_template_id' => $templateId,
        ]);
        if ($template === null || ($template->type ?? Application::TYPE_WORDPRESS) !== ($params['type'] ?? null)) {
            return $params;
        }
        unset($params['template'], $params['template_store']);

        return self::templateRecord($application, $template) + $params;
    }

    /**
     * The part of an install's record that names its template: the copy's
     * Engine name, or the store's container on the project's Engine and the
     * name there.
     *
     * @return array<string, mixed>
     */
    private static function templateRecord(Application $application, Application|TemplateSource $template): array
    {
        if ($template instanceof Application) {
            return ['template' => $template->engine_username];
        }

        return [
            'template' => $template->name,
            'template_store' => ['container' => $template->sourceOn($application->engine_id)['container'] ?? null, 'name' => $template->name],
        ];
    }

    /**
     * The `locale` is recorded for the paid edition's post-install steps, which
     * switch the copied site to it (the copy keeps the template's language).
     * A WordPress template's record carries the form's administrator, which
     * the job gives to the copied site (the password is dropped from the
     * record once the site is made).
     *
     * @param  array{url: string, title: string, locale: string|null, site_description: string, instance_template_id?: int}  $form
     * @param  array{admin_user: string, admin_email: string, admin_password: string}  $admin
     */
    private function startFromTemplate(Application $application, Application $template, array $form, array $admin): Application
    {
        $type = $template->type ?? Application::TYPE_WORDPRESS;
        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::IN_PROGRESS, 'params' => $form + self::templateRecord($application, $template) + [
                'type' => $type,
            ] + ($type === Application::TYPE_WORDPRESS ? $admin : []), 'error' => null],
        );
        $application->forceFill(['site_name' => $form['title']] + self::installingStatus($application))->save();
        $application->unsetRelation('wordpressInstall');

        InstallFromTemplateJob::dispatch($application->id);

        return $application;
    }

    /**
     * An install from a template in the template store: the recorded form
     * names the store's container on the project's Engine and the template,
     * and, for a WordPress template, the administrator the Engine sets
     * (the password is dropped from the record once the site is made).
     *
     * @param  array{url: string, title: string, locale: string|null, site_description: string, instance_template_id?: int}  $form
     * @param  array{admin_user: string, admin_email: string, admin_password: string}  $admin
     */
    private function startFromStoredTemplate(Application $application, TemplateSource $template, array $form, array $admin): Application
    {
        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::IN_PROGRESS, 'params' => $form + self::templateRecord($application, $template) + [
                'type' => $template->type,
            ] + ($template->wordpress ? $admin : []), 'error' => null],
        );
        $application->forceFill(['site_name' => $form['title']])->save();
        $application->unsetRelation('wordpressInstall');

        InstallFromTemplateJob::dispatch($application->id);

        return $application;
    }

    /**
     * The advanced form's clone. Only the advanced onboarding honours
     * `install_type`, as in 1.x (Community is always simple). A clone is
     * refused: the Engine's clone makes a new project, while the domain step
     * already made this one. A template is the edition's to decide
     * ({@see OnboardingTemplate}).
     *
     * @throws ValidationException
     */
    private function assertInstallType(HostingService $service, ?string $type): void
    {
        if ($type === 'clone' && $this->onboarding->mode($service) === ServiceOnboarding::ADVANCED) {
            throw ValidationException::withMessages(['install_type' => [self::NO_CLONE]]);
        }
    }

    /**
     * The typed `db_name` while the plan's form offers the field
     * (`standard_fields.database_name`, OnboardingStandardFormModal.vue:496-505);
     * Community's answer has it off, so Community keeps generating the name. The name
     * follows the Engine's grammar (`ValidatesMysqlName`, ≤ 64 characters with
     * the `<username>_` prefix, `DatabaseController::store`), checked before
     * the install starts.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function databaseName(Application $application, HostingService $service, array $params): ?string
    {
        $name = Payload::nullableString($params['db_name'] ?? null);
        if ($name === null || $name === '' || ! $this->offersDatabaseName($service)) {
            return null;
        }

        $prefix = $application->engine_username.'_';
        self::assertDatabaseName($name, str_starts_with($name, $prefix) ? 0 : strlen($prefix));

        return $name;
    }

    /**
     * The same check for a caller that creates the project itself, before it
     * does: refused only by the install, the name would leave an empty project
     * behind. The username is not known yet, so the longest one counts.
     *
     * @throws ValidationException
     */
    public function assertDatabaseNameFits(HostingService $service, ?string $name): void
    {
        if ($name !== null && $name !== '' && $this->offersDatabaseName($service)) {
            self::assertDatabaseName($name, ProjectName::MAX_LENGTH + strlen('_'));
        }
    }

    private function offersDatabaseName(HostingService $service): bool
    {
        return ($this->onboarding->homeFields($service)['standard_fields']['database_name'] ?? false) === true;
    }

    /**
     * @throws ValidationException
     */
    private static function assertDatabaseName(string $name, int $prefixLength): void
    {
        if (preg_match('/^[A-Za-z_-][A-Za-z0-9_-]*$/D', $name) !== 1) {
            throw ValidationException::withMessages(['db_name' => [self::DB_NAME_INVALID]]);
        }
        if ($prefixLength + strlen($name) > 64) {
            throw ValidationException::withMessages(['db_name' => [self::DB_NAME_TOO_LONG]]);
        }
    }

    /**
     * The site names the user's projects carry.
     *
     * @return list<string>
     */
    private function siteNames(Authenticatable $user): array
    {
        $names = [];
        foreach ($this->applications->forUser($user, refresh: false) as $application) {
            foreach ([$application->site_name, $application->name] as $name) {
                if (is_string($name) && $name !== '') {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * The given string, or the default when it is missing or empty.
     */
    private static function filled(mixed $value, string $default): string
    {
        $string = Payload::nullableString($value);

        return $string === null || $string === '' ? $default : $string;
    }

    /**
     * A WordPress locale for `wp core download --locale` and `wp/language`, or
     * null for the default (en_US). The CA sends WordPress locale codes
     * (`pl_PL`) and `en`; the 1.x default `english` and anything the Engine
     * would refuse (`WpCoreDownloadRequest` locale pattern) mean the default.
     */
    public static function locale(?string $language): ?string
    {
        if ($language === null || in_array($language, ['', 'en', 'en_US', 'english'], true)) {
            return null;
        }

        return preg_match('/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/', $language) === 1 ? $language : null;
    }
}

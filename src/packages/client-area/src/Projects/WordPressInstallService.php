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
use PanelAlpha\ClientArea\Provisioning\TemplateSource;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Api\ProjectsApi;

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

    /** The administrator login the Engine takes for a site made from a template in the template store. */
    public const string TEMPLATE_ADMIN_USER = '/^[A-Za-z0-9 _.@-]{1,60}$/';

    public const string TEMPLATE_ADMIN_USER_REFUSED = 'The administrator username may hold letters, digits, spaces and the characters _ . @ - only, 60 at most.';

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
        private readonly OnboardingTemplate $templates,
        private readonly WordPressInstallDefaults $defaults,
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
            return $this->startLocked($user, $application->refresh(), $params, $siteName);
        } finally {
            $lock->release();
        }
    }

    /**
     * {@see start()} under the project's start lock.
     *
     * @param  array<string, mixed>  $params
     */
    private function startLocked(Authenticatable $user, Application $application, array $params, ?string $siteName): Application
    {
        if ($application->isContainer()) {
            throw ValidationException::withMessages([self::NOT_CLASSIC]);
        }
        // Only the project the domain step created for this install is a
        // target: it carries the `onboarding_at` marker and nothing deployed
        // into it yet (ClassicOnboardingState). Any other project the caller
        // names - its domain is another site - is refused.
        if (! ClassicOnboardingState::isUntouchedOnboardingProject($application)) {
            throw ValidationException::withMessages([self::NOT_NEW_SITE]);
        }
        $existing = $application->wordpressInstall;
        if ($existing !== null && $existing->status !== WordPressInstall::FAILED) {
            throw ValidationException::withMessages([self::ALREADY_INSTALLING]);
        }
        $service = $this->services->ofApplication($application);
        $this->assertInstallType($service, Payload::nullableString($params['install_type'] ?? null));

        // The plan names the site; the default is the domain.
        $title = $siteName ?? $this->onboarding->siteName($service, Payload::nullableString($params['name'] ?? null), $this->siteNames($user));

        $email = Payload::nullableString($params['admin_email'] ?? null) ?? Payload::nullableString(data_get($user, 'email'));
        if ($email === null || $email === '') {
            throw ValidationException::withMessages(['admin_email' => [self::NO_ADMIN_EMAIL]]);
        }
        $email = self::wordpressEmail($email);

        $domain = (string) $application->domain;
        $dir = trim(Payload::string($params['dir'] ?? ''), '/');
        $title = $title === null || trim($title) === '' ? $domain : trim($title);

        // The plan's language and version where it decides them, and the
        // plan's default theme over the form's.
        $values = $this->defaults->resolve($service, $user, [
            'language' => Payload::nullableString($params['language'] ?? null),
            'version' => Payload::nullableString($params['version'] ?? null),
            'theme' => Payload::nullableString($params['theme'] ?? null),
        ]);
        $locale = self::locale($values['language']);

        // The description the user gave the AI site builders: kept for the
        // paid edition's onboarding solution, which builds the site from it.
        $description = Payload::string($params['site_description'] ?? null);

        $template = $this->template($application, $service, $params);
        if ($template instanceof TemplateSource) {
            // The Engine's own rule for the administrator of a site made from
            // a template, told on the form's field before anything is sent
            // (a plain install's login goes through WP-CLI and keeps its own).
            // Engine: core/app/Lib/Project/Create/CreateBody.php:399 (`source.wordpress.admin_user`)
            if (preg_match(self::TEMPLATE_ADMIN_USER, self::filled($params['admin_username'] ?? null, 'admin')) !== 1) {
                throw ValidationException::withMessages(['admin_username' => [self::TEMPLATE_ADMIN_USER_REFUSED]]);
            }

            return $this->startFromStoredTemplate($application, $template, [
                'url' => (Payload::nullableString($params['protocol'] ?? null) ?? 'https://').$domain,
                'title' => $title,
                'locale' => $locale,
                'site_description' => $description,
            ], [
                'admin_user' => self::filled($params['admin_username'] ?? null, 'admin'),
                'admin_email' => $email,
                'admin_password' => self::filled($params['admin_password'] ?? null, Str::password(16, symbols: false)),
            ]);
        }
        if ($template !== null) {
            return $this->startFromTemplate($application, $template, $title, (Payload::nullableString($params['protocol'] ?? null) ?? 'https://').$domain, $locale, $description, [
                'admin_user' => self::filled($params['admin_username'] ?? null, 'admin'),
                'admin_email' => $email,
                'admin_password' => self::filled($params['admin_password'] ?? null, Str::password(16, symbols: false)),
            ]);
        }
        $version = $values['version'];

        $install = [
            'url' => (Payload::nullableString($params['protocol'] ?? null) ?? 'https://').$domain.($dir === '' ? '' : '/'.$dir),
            'title' => $title,
            'admin_user' => self::filled($params['admin_username'] ?? null, 'admin'),
            'admin_email' => $email,
            'admin_password' => self::filled($params['admin_password'] ?? null, Str::password(16, symbols: false)),
            'locale' => $locale,
            'version' => $version === null || $version === '' || $version === 'latest' ? null : $version,
            'dir' => $dir,
            'db_prefix' => self::filled($params['db_prefix'] ?? null, 'wp_'),
            // The advanced form's database name, when the plan's form offers
            // it; otherwise the job generates one.
            'db_name' => $this->databaseName($application, $service, $params),
            'theme' => $values['theme'],
            'site_description' => $description,
        ];
        // A failed run may have left a database and user the Engine has not dropped yet.
        $install += array_intersect_key($existing->params ?? [], array_flip([InstallWordPressJob::CREATED, InstallWordPressJob::TO_DROP]));

        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::IN_PROGRESS, 'params' => $install, 'error' => null],
        );
        // Not active before WordPress answers: the account serves a
        // placeholder until the install ends, which settles the status again
        // (ApplicationSynchronizer::settleInstalled(); a failed one leaves it to the next sync).
        $application->forceFill(['site_name' => $title] + ($application->status === 'active' ? ['status' => 'pending'] : []))->save();
        $application->unsetRelation('wordpressInstall');

        InstallWordPressJob::dispatch($application->id);

        return $application;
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
     * Whether {@see retry()} re-runs the project's install: it failed, and it
     * did not make a new project from a template (the failed one is deleted
     * and another is made).
     */
    public function retryable(Application $application): bool
    {
        $install = $application->wordpressInstall;

        return $install !== null
            && $install->status === WordPressInstall::FAILED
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
        unset($params[InstallWordPressJob::SERVER_RETRIES]);
        $install->update(['status' => WordPressInstall::IN_PROGRESS, 'error' => null, 'params' => $params]);
        // A failed copy left the project empty, so it is filled again.
        if (Payload::nullableString($install->params['template'] ?? null) !== null) {
            InstallFromTemplateJob::dispatch($application->id);
        } else {
            InstallWordPressJob::dispatch($application->id);
        }

        return true;
    }

    /**
     * The template copy this install copies ({@see OnboardingTemplate}), or
     * null for a clean WordPress. The Engine copies only within itself, so the
     * copy must be on the project's Engine, and that Engine must fill a
     * project with a copy; otherwise the install is refused, as is the
     * advanced form's template install the edition answers with no template.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws ValidationException
     */
    private function template(Application $application, HostingService $service, array $params): Application|TemplateSource|null
    {
        $type = Payload::nullableString($params['install_type'] ?? null);
        $template = $this->templates->forInstall($service, $type, Payload::int($params['instance_template_id'] ?? null));
        if ($template === null) {
            // The advanced form asked for a template the edition does not
            // give: refused, never a clean WordPress.
            if ($type === 'template' && $this->onboarding->mode($service) === ServiceOnboarding::ADVANCED) {
                throw ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.template_not_offered'))]]);
            }

            return null;
        }
        if ($template instanceof TemplateSource) {
            // In the store every Engine reads: no Engine of its own, but it
            // fills only a project of its own kind.
            if (! $template->isOn($application->engine_id)) {
                throw ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.template_other_server'))]]);
            }
            if ($template->container !== $application->isContainer()) {
                throw ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.template_other_kind'))]]);
            }
            if (! (new ProjectsApi($application->engine()))->restoresTemplates()) {
                throw ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.template_engine_outdated'))]]);
            }

            return $template;
        }
        if ($template->engine_id !== $application->engine_id) {
            throw ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.template_other_server'))]]);
        }
        if (! (new ProjectsApi($application->engine()))->fillsWithCopy()) {
            throw ValidationException::withMessages(['instance_template_id' => [Payload::string(__('client-area::general.template_engine_outdated'))]]);
        }

        return $template;
    }

    /**
     * The `locale` is recorded for the paid edition's post-install steps, which
     * switch the copied site to it (the copy keeps the template's language).
     * A WordPress template's record carries the form's administrator, which
     * the job gives to the copied site (the password is dropped from the
     * record once the site is made).
     *
     * @param  array{admin_user: string, admin_email: string, admin_password: string}  $admin
     */
    private function startFromTemplate(Application $application, Application $template, string $title, string $url, ?string $locale, string $description, array $admin): Application
    {
        $type = $template->type ?? Application::TYPE_WORDPRESS;
        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::IN_PROGRESS, 'params' => [
                'url' => $url,
                'title' => $title,
                'template' => $template->engine_username,
                'type' => $type,
                'locale' => $locale,
                'site_description' => $description,
            ] + ($type === Application::TYPE_WORDPRESS ? $admin : []), 'error' => null],
        );
        $application->forceFill(['site_name' => $title])->save();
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
     * @param  array{url: string, title: string, locale: string|null, site_description: string}  $form
     * @param  array{admin_user: string, admin_email: string, admin_password: string}  $admin
     */
    private function startFromStoredTemplate(Application $application, TemplateSource $template, array $form, array $admin): Application
    {
        $source = $template->sourceOn($application->engine_id);
        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::IN_PROGRESS, 'params' => $form + [
                'template' => $template->name,
                'template_store' => ['container' => $source['container'] ?? null, 'name' => $template->name],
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
        $offered = $this->onboarding->homeFields($service)['standard_fields']['database_name'] ?? false;
        $name = Payload::nullableString($params['db_name'] ?? null);
        if ($offered !== true || $name === null || $name === '') {
            return null;
        }

        if (preg_match('/^[A-Za-z_-][A-Za-z0-9_-]*$/D', $name) !== 1) {
            throw ValidationException::withMessages(['db_name' => [self::DB_NAME_INVALID]]);
        }
        $prefix = $application->engine_username.'_';
        if (strlen(str_starts_with($name, $prefix) ? $name : $prefix.$name) > 64) {
            throw ValidationException::withMessages(['db_name' => [self::DB_NAME_TOO_LONG]]);
        }

        return $name;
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

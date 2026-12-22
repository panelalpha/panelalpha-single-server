<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Access\SingleUserMode;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Contracts\AdminSetup;
use PanelAlpha\ClientArea\Contracts\HomeAdminBlock;
use PanelAlpha\ClientArea\Contracts\HomeBillingFlags;
use PanelAlpha\ClientArea\Contracts\HomeResellerBranding;
use PanelAlpha\ClientArea\Contracts\GoogleAnalyticsStatus;
use PanelAlpha\ClientArea\Contracts\HostResellerBranding;
use PanelAlpha\ClientArea\Contracts\UncompletedImports;
use PanelAlpha\ClientArea\Contracts\ServiceDirectory;
use PanelAlpha\ClientArea\Contracts\SingleServerDefaultUser;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Access\EditionMode;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\PanelUrl;
use PanelAlpha\ClientArea\Contracts\RunningEdition;
use PanelAlpha\ClientArea\Contracts\HubLogin;
use PanelAlpha\ClientArea\Contracts\HubPairingStatus;
use PanelAlpha\ClientArea\Contracts\GoCatalogAccess;
use PanelAlpha\ClientArea\Contracts\SetupState;
use PanelAlpha\ClientArea\Contracts\UserApiPolicy;
use PanelAlpha\ClientArea\Support\DateFormats;
use PanelAlpha\ClientArea\UserApi\UserApiKind;
use PanelAlpha\ClientArea\UserApi\UserApiRegistrar;

/**
 * The /home payload the Client Area boots from. A guest gets
 * the public part of the `app` block only; a signed-in user the whole
 * `app` block and the `user` envelope, with the one "virtual service" the
 * single-server CA works with (Community is a single-server panel with a single
 * Engine, so the panel presents exactly one service whose hosting accounts are
 * the Engine projects, {@see HomeServices}).
 *
 * Kept in the host app because it describes the panel itself (settings, users,
 * the single server), not one application; it resolves the Engine through the
 * edition contracts, never directly.
 */
final class HomePayload
{
    private const DEFAULT_NAME = 'My Server';

    /** The Admin Area's path on every panel host (src/config/nginx.conf `location ^~ /admin/`). */
    private const ADMIN_AREA_PATH = '/admin/';

    public function __construct(
        private readonly HomeServices $homeServices,
        private readonly PanelUrl $panelUrl,
        private readonly EngineRunningTasks $runningTasks,
        private readonly ServiceDirectory $services,
        private readonly HomeAdminBlock $adminBlock,
        private readonly AdminSetup $adminSetup,
        private readonly UncompletedImports $uncompletedImports,
        private readonly GoogleAnalyticsStatus $googleAnalytics,
        private readonly SetupState $setup,
        private readonly PanelEdition $edition,
        private readonly HubLogin $hubLogin,
        private readonly HubPairingStatus $hubPairingStatus,
        private readonly GoCatalogAccess $goCatalog,
        private readonly HomeBillingFlags $billingFlags,
        private readonly HomeResellerBranding $resellerBranding,
        private readonly HostResellerBranding $hostBranding,
        private readonly PlanFeatures $plan,
        private readonly UserApiPolicy $apiPolicy,
        private readonly SingleServerDefaultUser $defaultUser,
        private readonly ClientAreaCapabilities $capabilities,
        private readonly RunningEdition $running,
    ) {}

    /**
     * A visitor who is not signed in gets {@see guestApp()} only; the rest of
     * the `app` block and the `user` block need a session.
     *
     * @return array{app: array<string, mixed>, user?: array<string, mixed>, admin?: array<string, mixed>}
     */
    public function build(?User $user = null): array
    {
        $user ??= Auth::user();

        if (! $user instanceof User) {
            return ['app' => $this->brandedByHost($this->guestApp())];
        }

        $branded = $this->brandedFor($user);
        if (! $this->plan->has(PlanFeature::BRANDING)) {
            // Without branding a reseller's theme does not reach the client either;
            // the brand name and reseller_settings stay.
            $branded['app']['theme'] = ClientAreaTheme::DEFAULT;
        }
        // A user who never chose keeps the default of the theme they are shown.
        $darkMode = $user->dark_mode ?? ClientAreaTheme::darkMode($branded['app']);
        $data = ['app' => ClientAreaTheme::withDarkMode($branded['app'], $darkMode)];
        // What the Client Area offers this user ({@see ClientAreaCapabilities}):
        // the one thing it reads to show more or less, in every edition.
        $data['app']['capabilities'] = $this->capabilities->capabilities($user, $data['app']);
        $data['user'] = $this->user($user, $branded['reseller_settings']);

        // The admin who signed in as this user (never in Community).
        $admin = $this->adminBlock->forCurrentSession();
        if ($admin !== null) {
            $data['admin'] = $admin;
        }

        return $data;
    }

    /**
     * The user's own reseller brand (a reseller's, or a sub-user's reseller's; none in Community) over the panel's
     * theme, so what it leaves out is the panel's, never another reseller's. Only a user whose own brand changes
     * nothing gets the brand of the domain the Client Area is opened on.
     *
     * @return array{app: array<string, mixed>, reseller_settings: array<string, mixed>|null}
     */
    private function brandedFor(User $user): array
    {
        $panel = $this->app();
        $own = $this->resellerBranding->forUser($user, $panel);
        if ($own['app'] !== $panel) {
            return $own;
        }

        return ['app' => $this->brandedByHost($panel), 'reseller_settings' => $own['reseller_settings']];
    }

    /**
     * The brand of the reseller whose domain the Client Area is opened on
     * (none in Community). Without branding in the plan the panel's theme
     * stays, as it does for a signed-in reseller's sub-user.
     *
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     */
    private function brandedByHost(array $app): array
    {
        $branded = $this->hostBranding->forHost(self::brandHost(), $app);
        if (! $this->plan->has(PlanFeature::BRANDING) && array_key_exists('theme', $app)) {
            $branded['theme'] = $app['theme'];
        }

        return $branded;
    }

    /**
     * The host the Client Area runs on: the `Origin` host a browser sends on
     * a cross-origin call (old `getCurrentBrandDomainByOrigin()`), else the
     * request's own host.
     */
    private static function brandHost(): string
    {
        $request = request();
        $origin = parse_url(Payload::string($request->headers->get('origin')), PHP_URL_HOST);

        return strtolower(is_string($origin) && $origin !== '' ? $origin : $request->getHost());
    }

    /**
     * The `app` block for a visitor who is not signed in: what the SPA
     * shell, the login and sign-up pages and the first-run wizard read before
     * a session exists. No Engine state, pairing or task flags.
     *
     * @return array<string, mixed>
     */
    public function guestApp(): array
    {
        $app = [
            ...$this->publicApp($this->billingFlags->flags()),
            // Only a guest can be in first-run setup; an authenticated /home
            // runs no `users` query (the SQL pin in Legacy/User/HomeTest).
            'setup_required' => $this->setup->required(),
            // The account from the delivered first-user variables could not be
            // created: the wizard stays closed and the login page says what to
            // fix (SetupState::blocked(), the Community package's answer).
            'setup_blocked' => $this->setup->blocked(),
        ];
        // Where a panel whose setup is not this Client Area's wizard is set up
        // while nobody can sign in here yet ({@see setupUrl()}).
        $app['setup_url'] = $this->setupUrl($app);
        // The panel's capabilities without a user: the route guards read
        // them before sign-in (the wizard's steps, `/sso-login`).
        $app['capabilities'] = $this->capabilities->capabilities(null, $app);

        return $app;
    }

    /**
     * The guest `/home`'s `setup_url`: the Admin Area (`/admin/`) while a paid
     * panel has no user and no sign-up, else null. A paid panel is set up in its
     * Admin Area; until then nobody can sign in to this Client Area.
     *
     * @param  array<string, mixed>  $app  the guest `app` block so far
     */
    private function setupUrl(array $app): ?string
    {
        if (($app['community_panel'] ?? false) === true || ($app['registration_enabled'] ?? false) === true) {
            return null;
        }

        // The paid Admin Area knows whether its administrator exists: the
        // install makes the default client first, so a client user does not
        // mean the panel is set up.
        $adminSetup = $this->adminSetup->required();
        if ($adminSetup !== null) {
            return $adminSetup ? self::ADMIN_AREA_PATH : null;
        }

        return User::query()->exists() ? null : self::ADMIN_AREA_PATH;
    }

    /**
     * The signed-in user's `app` block: {@see publicApp()} plus the panel's
     * links, integrations, the single server's task and import flags, the
     * Hub pairing and the MCP URL. No `beta_mode`: v1 has no beta mode.
     * `billing_enabled` is none in Community, the paid Admin Area's
     * background-billing settings otherwise. A signed-in user is past the
     * first-run wizard, so `setup_required` is false and `setup_url` (the
     * guest `/home`'s key) is null.
     *
     * @return array<string, mixed>
     */
    public function app(): array
    {
        $billing = $this->billingFlags->flags();

        return [
            ...$this->publicApp($billing, $this->signedInIntegrations(), $this->singleServerState()),
            ...$this->panelLinks(),
            'billing_enabled' => $billing['billing_enabled'],
            'setup_required' => false,
            'setup_url' => null,
            ...$this->hubFlags(),
            'mcp_url' => $this->mcpUrl(),
            'ai_console' => $this->aiConsole(),
            'version' => $this->ownerVersion(),
        ];
    }

    /** @return array<string, mixed> */
    private function signedInIntegrations(): array
    {
        return [
            'report_provider_enabled' => true,
            'google_analytics_enabled' => $this->googleAnalytics->enabled(),
            'preview_site_provider_enabled' => false,
            'atarim_enabled' => Atarim::isEnabled(),
        ];
    }

    /** @return array<string, mixed> */
    private function singleServerState(): array
    {
        return [
            'server_id' => null,
            'has_running_tasks' => $this->runningTasks->get(),
            'has_uncompleted_imports' => $this->uncompletedImports->exists(),
        ];
    }

    /**
     * `page_speed_enabled` is the old PageSpeed switch, which v1 does not
     * have: with it on, a project without Lighthouse scores would get empty
     * rings instead of the no-data note.
     *
     * @return array<string, mixed>
     */
    private function panelLinks(): array
    {
        return [
            'documentation_link' => Setting::get('system.documentation-link'),
            'order_custom_ssl_certificate_link' => Setting::get('system.order-ssl-certificate-link'),
            'page_speed_enabled' => false,
            'upload_max_bytes' => Payload::int(config('client-area.upload_max_bytes')) ?? 268435456,
        ];
    }

    /**
     * `hub_paired` is the Community menu reminder to pair with PanelAlpha Hub
     * (UserInfoDropdown.vue). `go_catalog` is the onboarding's PanelAlpha Go
     * source: paired with the Hub or licensed (no Hub or Go call; `GET /api/go`
     * says whether Go answers).
     *
     * @return array{hub_paired: bool, go_catalog: bool}
     */
    private function hubFlags(): array
    {
        return [
            'hub_paired' => $this->hubPairingStatus->paired(),
            'go_catalog' => $this->goCatalog->available(),
        ];
    }

    /**
     * The panel's version, for the Community owner's Settings: the paid
     * editions show it in the Admin Area, and their clients' Client Area
     * carries the hosting company's brand, not ours.
     */
    private function ownerVersion(): ?string
    {
        return SingleUserMode::active(app()) ? Payload::nullableString(config('system.version')) : null;
    }

    /**
     * The AI Console's switch as the package's `ConsoleSwitch` reads it, without its classes (it may be left out):
     * without the package the tab is off; with it, the release must offer it, then the panel's
     * `ai-console-enabled` switch wins. A multi-user panel's console stays off until its administrator turns it on.
     */
    private function aiConsole(): bool
    {
        $configured = Payload::bool(config('ai-console.enabled'));
        if ($configured === null || config('ai-console.available') !== true) {
            return false;
        }
        $stored = Setting::get('ai-console-enabled');
        $stored = $stored === null ? null : filter_var(trim($stored), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $stored ?? (SingleUserMode::active(app()) && $configured);
    }

    /**
     * The fields a guest and a user share: branding, languages, custom code,
     * the sign-up flags, the social providers, the login page's
     * "Sign in with PanelAlpha" and the plan's Business locks
     * (`single_server.wordpress_catalog`, `single_server.direct_billing`,
     * `project_templates`, `resellers`, `branding_enabled`). {@see app()} adds
     * its own `integrations` and `single_server` keys.
     *
     * `integrations.auth` holds the login page's social buttons. `hub_login`
     * is "Sign in with PanelAlpha" on the login page (Login.vue:547-548): the
     * Community panel once paired with PanelAlpha Connect (community); the
     * button needs it before sign-in, so a guest learns whether the panel is
     * paired. A demo panel ({@see DemoMode}) answers 403 to what a reload of
     * the panel would not undo, so `demo_mode` lets a client say so up front.
     *
     * @param  array{billing_enabled: bool, registration_enabled: bool, registration_tos: string|null, recaptcha_site_key: string|null, from_control_panel_registration: array{tos: string|null}}  $billing
     * @param  array<string, mixed>  $integrations
     * @param  array<string, mixed>  $singleServer
     * @return array<string, mixed>
     */
    private function publicApp(array $billing, array $integrations = [], array $singleServer = []): array
    {
        $languages = PanelLanguageList::all();
        $branding = $this->plan->has(PlanFeature::BRANDING);
        $edition = $this->edition->edition();

        return [
            ...$this->panelIdentity($languages, $branding),
            ...self::signUp($billing),
            'integrations' => [
                'auth' => SocialProviders::enabled(),
                ...$integrations,
            ],
            ...$this->editionFields($edition, $singleServer),
            ...$this->planLocks(),
            'hub_login' => $this->hubLogin->available(),
            ...self::appearance($branding),
            'demo_mode' => DemoMode::on(),
        ];
    }

    /**
     * The panel's name, languages and support link, and the custom code a
     * plan with branding adds.
     *
     * @param  list<string>  $languages
     * @return array<string, mixed>
     */
    private function panelIdentity(array $languages, bool $branding): array
    {
        return [
            'name' => self::nonEmpty(Setting::get('userapp.name', self::DEFAULT_NAME), self::DEFAULT_NAME),
            'default_language' => self::nonEmpty(Setting::get('userapp.default-language', 'en'), 'en'),
            'default_date_format' => DateFormats::normalize(Setting::get('userapp.default-date-format')),
            'support_link' => $this->businessLink('system.support-link'),
            'languages' => $languages,
            'language_flags' => PanelLanguageList::flagsOf($languages),
            'custom_js_header' => $branding ? Setting::get('userapp.custom-js-header') : null,
            'custom_js_footer' => $branding ? Setting::get('userapp.custom-js-footer') : null,
            'custom_css' => $branding ? Setting::get('userapp.custom-css') : null,
        ];
    }

    /**
     * Sign-up: the login page's link, the terms and the reCAPTCHA key of the
     * sign-up page.
     *
     * @param  array{billing_enabled: bool, registration_enabled: bool, registration_tos: string|null, recaptcha_site_key: string|null, from_control_panel_registration: array{tos: string|null}}  $billing
     * @return array<string, mixed>
     */
    private static function signUp(array $billing): array
    {
        return [
            'registration_enabled' => $billing['registration_enabled'],
            'registration_tos' => $billing['registration_tos'],
            'recaptcha_site_key' => $billing['recaptcha_site_key'],
            'from_control_panel_registration' => $billing['from_control_panel_registration'],
        ];
    }

    /**
     * `edition` is the name of the edition the panel runs ({@see RunningEdition}),
     * for display and telemetry: Community on a paid image whose licence does
     * not cover it. The Client Area decides nothing by it: what it offers is
     * `capabilities` ({@see ClientAreaCapabilities}).
     *
     * `community_panel` and `single_server.active` are derived from the panel's
     * edition ({@see PanelEdition}), which keeps the paid mode under such a
     * licence, for older readers: the Community panel (its Tasks and Settings
     * pages instead of the Admin Area link) and the single-server mode (false
     * in Multi, the old multi-server edition).
     *
     * The Business locks the Admin Area `/home` sends under the same names,
     * from the same plan, so every edition reports each one: true on Business,
     * false (locked) on Pro and Community. The Client Area reads its own offer
     * from `capabilities`; these say what the plan has.
     *
     * @param  array<string, mixed>  $singleServer
     * @return array<string, mixed>
     */
    private function editionFields(string $edition, array $singleServer): array
    {
        return [
            'edition' => $this->running->running(),
            'community_panel' => EditionMode::isCommunity($edition),
            'single_server' => [
                'active' => ! EditionMode::isMultiServer($edition),
                'wordpress_catalog' => $this->plan->has(PlanFeature::WORDPRESS_CATALOG),
                'direct_billing' => $this->plan->has(PlanFeature::DIRECT_BILLING),
                ...$singleServer,
            ],
        ];
    }

    /**
     * Project templates and resellers, the Admin Area `/home`'s other two
     * plan locks: templates on both Business plans, resellers on Multi Server
     * Business alone.
     *
     * @return array{project_templates: bool, resellers: bool}
     */
    private function planLocks(): array
    {
        return [
            'project_templates' => $this->plan->has(PlanFeature::PROJECT_TEMPLATES),
            'resellers' => $this->plan->has(PlanFeature::MULTI_SERVER),
        ];
    }

    /**
     * The panel's theme; the Client Area hides its StyleManager without branding.
     *
     * @return array<string, mixed>
     */
    private static function appearance(bool $branding): array
    {
        return [
            'theme' => $branding ? ClientAreaTheme::saved() : ClientAreaTheme::DEFAULT,
            'branding_enabled' => $branding,
        ];
    }

    /**
     * The CA shows the Admin Area dropdown to the single-server default user
     * alone (`is_ss_default`; Multi has none). `hosting` is the My Server
     * pages this panel offers the user, the Client Area's route gate and
     * menu. `two_factor_auth_required`: the admin-forced 2FA deadline passed;
     * never set in Community, which has no security policy.
     *
     * @param  array<string, mixed>|null  $resellerSettings  the reseller's own settings, else null
     * @return array<string, mixed>
     */
    public function user(User $user, ?array $resellerSettings = null): array
    {
        $language = self::nonEmpty($user->language ?? null, self::nonEmpty(Setting::get('userapp.default-language'), 'en'));
        $hostingServices = $this->services->forUser($user);

        return [
            ...self::profile($user, $language),
            'services' => $this->homeServices->services($user, $hostingServices),
            'reseller_settings' => $resellerSettings,
            'is_ss_default' => ! EditionMode::isMultiServer($this->edition->edition())
                && $this->defaultUser->isDefault($user),
            ...$this->orderLinks(),
            'has_hosting_access' => true,
            'hosting' => $this->homeServices->hosting($user, $hostingServices),
            'password_change_required' => (bool) $user->password_change_required,
            'password_generated' => (bool) $user->password_generated,
            'two_factor_auth_required' => $user->twoFactorAuthRequired(),
            'api_access' => $this->apiAccess($user),
        ];
    }

    /** @return array<string, mixed> */
    private static function profile(User $user, string $language): array
    {
        return [
            // The page sends it back with every call ({@see \App\Http\Middleware\RefuseOtherPageUser}).
            'id' => $user->id,
            'email' => $user->email,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'name' => $user->name,
            'company_name' => $user->company_name,
            'language' => $language,
            'dark_mode' => (bool) $user->dark_mode,
            'gravatar_hash' => $user->gravatarHash(),
            'two_factor_auth_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            'new_device_detection' => self::nonEmpty($user->new_device_detection, 'ip, device, browser'),
        ];
    }

    /** @return array{order_service_link: string|null, service_unsuspend_link: string|null, order_domain_link: string|null} */
    private function orderLinks(): array
    {
        return [
            'order_service_link' => $this->businessLink('system.order-service-link'),
            'service_unsuspend_link' => $this->businessLink('system.unsuspend-service-link'),
            'order_domain_link' => $this->businessLink('system.order-domain-link'),
        ];
    }

    /**
     * The panel's own API the user may use now: the paid editions' "API" tab
     * shows when either is on. Null in the Community panel, whose REST and MCP
     * keys are in Settings, and where no edition mounted the user API.
     *
     * @return array{rest: bool, mcp: bool}|null
     */
    private function apiAccess(User $user): ?array
    {
        if (EditionMode::isCommunity($this->edition->edition()) || ! UserApiRegistrar::mounted()) {
            return null;
        }

        return [
            'rest' => $this->apiPolicy->enabled($user, UserApiKind::REST),
            'mcp' => $this->apiPolicy->enabled($user, UserApiKind::MCP),
        ];
    }

    /**
     * The MCP server URL a client connects to: the panel's public origin (the
     * same one its other links use) plus `/mcp`, served by the panel's MCP
     * proxy. Null when the panel has no URL configured at all. The panel's
     * `/mcp` proxies to the Engine with the client's token; the Engine's
     * address (its port 2011) refuses a client token, so it is never handed out.
     */
    private function mcpUrl(): ?string
    {
        $base = $this->panelUrl->base();

        return $base === '' ? null : $base.'/mcp';
    }

    /**
     * A link setting that reaches clients only on Business and Multi, the
     * editions where the admin can edit it: its value, or null when it is
     * empty or the plan is not Business.
     */
    private function businessLink(string $key): ?string
    {
        if (! $this->plan->has(PlanFeature::MULTIPLE_SERVICES)) {
            return null;
        }
        $value = Setting::get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A configured value that may be null or empty falls back to the old default.
     */
    private static function nonEmpty(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }
}

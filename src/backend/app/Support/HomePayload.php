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

        $app = $this->brandedByHost($this->app());
        // A user who never chose keeps the panel theme's default, read
        // before a reseller's theme replaces the panel's.
        $darkMode = $user->dark_mode ?? ClientAreaTheme::darkMode($app);
        // A reseller's or a sub-user's brand (none in Community).
        $branded = $this->resellerBranding->forUser($user, $app);
        if (! $this->plan->has(PlanFeature::BRANDING)) {
            // Without branding a reseller's theme does not reach the client either;
            // the brand name and reseller_settings stay.
            $branded['app']['theme'] = ClientAreaTheme::DEFAULT;
        }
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
     *
     * @return array<string, mixed>
     */
    public function app(): array
    {
        $billing = $this->billingFlags->flags();

        return [
            ...$this->publicApp(
                $billing,
                integrations: [
                    'report_provider_enabled' => true,
                    'google_analytics_enabled' => $this->googleAnalytics->enabled(),
                    'preview_site_provider_enabled' => false,
                    'atarim_enabled' => Atarim::isEnabled(),
                ],
                singleServer: [
                    'server_id' => null,
                    'has_running_tasks' => $this->runningTasks->get(),
                    'has_uncompleted_imports' => $this->uncompletedImports->exists(),
                ],
            ),
            'documentation_link' => Setting::get('system.documentation-link'),
            'order_custom_ssl_certificate_link' => Setting::get('system.order-ssl-certificate-link'),
            // The old PageSpeed switch, which v1 does not have: with it on, a project
            // without Lighthouse scores would get empty rings instead of the no-data note.
            'page_speed_enabled' => false,
            'upload_max_bytes' => Payload::int(config('client-area.upload_max_bytes')) ?? 268435456,
            // Billing: none in Community, the paid Admin Area's
            // background-billing settings otherwise.
            'billing_enabled' => $billing['billing_enabled'],
            // First-run wizard flag: a signed-in user is past it.
            'setup_required' => false,
            // The same key as the guest `/home`: a signed-in user's panel is set up.
            'setup_url' => null,
            // The Community menu reminder to pair with PanelAlpha Hub (UserInfoDropdown.vue).
            'hub_paired' => $this->hubPairingStatus->paired(),
            // The onboarding's PanelAlpha Go source: paired with the Hub or
            // licensed (no Hub or Go call; `GET /api/go` says whether Go answers).
            'go_catalog' => $this->goCatalog->available(),
            // Connect AI server URL: the panel's own `/mcp`, which proxies to
            // the Engine with the client's token. The Engine's address (its
            // port 2011) refuses a client token, so it is never handed out.
            'mcp_url' => $this->mcpUrl(),
            // The AI Console package may be left out, and then the tab is off; with it,
            // the release must offer it, then the panel's `ai-console-enabled` switch wins.
            'ai_console' => $this->aiConsole(),
            // The panel's version, for the Community owner's Settings: the
            // paid editions show it in the Admin Area, and their clients'
            // Client Area carries the hosting company's brand, not ours.
            'version' => SingleUserMode::active(app()) ? Payload::nullableString(config('system.version')) : null,
        ];
    }

    /** The AI Console's switch as the package's `ConsoleSwitch` reads it, without its classes (it may be left out). */
    private function aiConsole(): bool
    {
        $configured = Payload::bool(config('ai-console.enabled'));
        if ($configured === null || config('ai-console.available') !== true) {
            return false;
        }
        $stored = Setting::get('ai-console-enabled');
        $stored = $stored === null ? null : filter_var(trim($stored), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        // A multi-user panel's console stays off until its administrator turns it on.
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
            'name' => self::nonEmpty(Setting::get('userapp.name', self::DEFAULT_NAME), self::DEFAULT_NAME),
            'default_language' => self::nonEmpty(Setting::get('userapp.default-language', 'en'), 'en'),
            'default_date_format' => DateFormats::normalize(Setting::get('userapp.default-date-format')),
            'support_link' => $this->businessLink('system.support-link'),
            'languages' => $languages,
            'language_flags' => PanelLanguageList::flagsOf($languages),
            'custom_js_header' => $branding ? Setting::get('userapp.custom-js-header') : null,
            'custom_js_footer' => $branding ? Setting::get('userapp.custom-js-footer') : null,
            'custom_css' => $branding ? Setting::get('userapp.custom-css') : null,
            // Sign-up: the login page's link, the terms and
            // the reCAPTCHA key of the sign-up page.
            'registration_enabled' => $billing['registration_enabled'],
            'registration_tos' => $billing['registration_tos'],
            'recaptcha_site_key' => $billing['recaptcha_site_key'],
            'from_control_panel_registration' => $billing['from_control_panel_registration'],
            'integrations' => [
                // The login page's social buttons.
                'auth' => SocialProviders::enabled(),
                ...$integrations,
            ],
            // The name of the edition the panel runs ({@see RunningEdition}),
            // for display and telemetry: Community on a paid image whose
            // licence does not cover it. The Client Area decides nothing by
            // it: what it offers is `capabilities` ({@see ClientAreaCapabilities}).
            'edition' => $this->running->running(),
            // Derived from the panel's edition ({@see PanelEdition}), which
            // keeps the paid mode under such a licence, for older readers: the Community panel
            // (its Tasks and Settings pages instead of the Admin Area link) and
            // the single-server mode (false in Multi, the old multi-server
            // edition).
            'community_panel' => EditionMode::isCommunity($edition),
            'single_server' => [
                'active' => ! EditionMode::isMultiServer($edition),
                // The Business locks the Admin Area `/home` sends under the
                // same names, from the same plan, so every edition reports
                // each one: true on Business, false (locked) on Pro and
                // Community. The Client Area reads its own offer from
                // `capabilities`; these say what the plan has.
                'wordpress_catalog' => $this->plan->has(PlanFeature::WORDPRESS_CATALOG),
                'direct_billing' => $this->plan->has(PlanFeature::DIRECT_BILLING),
                ...$singleServer,
            ],
            // Project templates and resellers, the Admin Area `/home`'s other
            // two plan locks: templates on both Business plans, resellers on
            // Multi Server Business alone.
            'project_templates' => $this->plan->has(PlanFeature::PROJECT_TEMPLATES),
            'resellers' => $this->plan->has(PlanFeature::MULTI_SERVER),
            // "Sign in with PanelAlpha" on the login page (Login.vue:547-548):
            // the Community panel once paired with PanelAlpha Connect (community).
            // The button needs it before sign-in, so a guest learns whether
            // the panel is paired.
            'hub_login' => $this->hubLogin->available(),
            'theme' => $branding ? ClientAreaTheme::saved() : ClientAreaTheme::DEFAULT,
            // The Client Area hides its StyleManager without it.
            'branding_enabled' => $branding,
            // A demo panel ({@see DemoMode}): what a reload of the panel would
            // not undo answers 403, so a client can say so up front.
            'demo_mode' => DemoMode::on(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $resellerSettings  the reseller's own settings, else null
     * @return array<string, mixed>
     */
    public function user(User $user, ?array $resellerSettings = null): array
    {
        $language = self::nonEmpty($user->language ?? null, self::nonEmpty(Setting::get('userapp.default-language'), 'en'));
        $hostingServices = $this->services->forUser($user);

        return [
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
            'services' => $this->homeServices->services($user, $hostingServices),
            'reseller_settings' => $resellerSettings,
            // The CA shows the Admin Area dropdown to the single-server
            // default user alone. Multi has none.
            'is_ss_default' => ! EditionMode::isMultiServer($this->edition->edition())
                && $this->defaultUser->isDefault($user),
            'order_service_link' => $this->businessLink('system.order-service-link'),
            'service_unsuspend_link' => $this->businessLink('system.unsuspend-service-link'),
            'order_domain_link' => $this->businessLink('system.order-domain-link'),
            'has_hosting_access' => true,
            // The My Server pages this panel offers the user, the Client Area's
            // route gate and menu.
            'hosting' => $this->homeServices->hosting($user, $hostingServices),
            'password_change_required' => (bool) $user->password_change_required,
            'password_generated' => (bool) $user->password_generated,
            // The admin-forced 2FA deadline passed; never set in
            // Community, which has no security policy.
            'two_factor_auth_required' => $user->twoFactorAuthRequired(),
            'api_access' => $this->apiAccess($user),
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
     * proxy. Null when the panel has no URL configured at all.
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

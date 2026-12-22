<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PanelAlpha\ClientArea\Access\Capability;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\AdminSetup;
use PanelAlpha\ClientArea\Contracts\ClientAreaCapabilities;
use PanelAlpha\ClientArea\Contracts\GoogleAnalyticsStatus;
use PanelAlpha\ClientArea\Contracts\HomeBillingFlags;
use PanelAlpha\ClientArea\Contracts\HomeResellerBranding;
use PanelAlpha\ClientArea\Contracts\LicenceType;
use PanelAlpha\ClientArea\Contracts\PanelEdition;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\RunningEdition;
use PanelAlpha\ClientArea\Contracts\ServiceDnsEmail;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Services\HostingService;
use PanelAlpha\ClientArea\Support\NoServiceDnsEmail;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use Tests\Feature\ClientArea\EngineFixtures;
use Tests\TestCase;

/**
 * @see packages/client-area/src/store/store.js (the /home payload)
 * @see packages/api/app/Http/Controllers/AuthController.php:831-962 (old home())
 */
class HomeTest extends TestCase
{
    use EngineFixtures, RefreshDatabase;

    /**
     * Community has no billing and no sign-up, so the Client Area hides
     * the Billing and Services pages and the sign-up link (the controller's
     * `NoHomeBillingFlags`; the paid product answers its background-billing
     * settings, packages/edition-pro/tests/ClientArea/UserBillingTest).
     */
    public function test_free_offers_no_billing_and_no_sign_up(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:413 (registration_enabled)
        $this->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('app.registration_enabled', false)
            ->assertJsonPath('app.registration_tos', null)
            ->assertJsonPath('app.recaptcha_site_key', null)
            ->assertJsonPath('app.from_control_panel_registration', ['tos' => null]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/shell/navbar/user-menu-rules.ts:12 (billing_enabled)
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('app.billing_enabled', false)
            ->assertJsonPath('app.registration_enabled', false);
    }

    /**
     * Community has no resellers, so a user is never one (the
     * controller's `NoHomeResellerBranding`: the Client Area shows no Reseller
     * Area) and the panel keeps its own name and theme, with no
     * `default_theme`; the paid product answers the reseller settings,
     * packages/edition-pro/tests/ClientArea/ResellerAreaTest.
     */
    public function test_community_has_no_reseller_area(): void
    {
        Setting::set('userapp.name', 'Acme Panel');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/style-manager/style-manager-rules.ts:106 (isUserReseller)
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('user.reseller_settings', null)
            ->assertJsonPath('app.name', 'Acme Panel')
            ->assertJsonPath('app.theme.colors.base', '#07C07E')
            ->assertJsonMissingPath('app.default_theme');
    }

    /**
     * Community has no plans and no admin catalog,
     * so every service keeps the simple onboarding – the wizard opens no theme
     * step and no advanced form (the controller's `SimpleServiceOnboarding`) –
     * and the five catalog routes are not served;
     * the paid product answers the plan's onboarding and the admin's catalog,
     * packages/edition-pro/tests/ClientArea/OnboardingCatalogTest.
     */
    public function test_free_offers_the_simple_onboarding_without_the_admin_catalog(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding-service.ts:15 (the mode and the theme step)
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('user.services.0.install_method', 'simple')
            ->assertJsonPath('user.services.0.onboarding_mode', 'simple')
            ->assertJsonPath('user.services.0.choose_theme', false)
            ->assertJsonPath('user.services.0.standard_fields', array_fill_keys(['language', 'database_name', 'database_prefix', 'admin_username', 'admin_email', 'admin_password'], false))
            ->assertJsonPath('user.services.0.plan_default_theme', null)
            ->assertJsonPath('user.services.0.quick_allow_to_choose_themes', false)
            ->assertJsonPath('user.services.0.is_installed_from_template', false)
            ->assertJsonPath('user.services.0.standard_force_template', false);

        foreach ([
            '/api/projects/onboarding/theme-categories',
            '/api/projects/onboarding/1/themes-from-category',
            '/api/projects/onboarding/recommended-themes',
            '/api/projects/onboarding/theme/1/screenshot',
            '/api/instances/onboarding/theme/1/screenshot',
            '/api/projects/wordpress-templates',
        ] as $url) {
            // CA: src/frontend/client-area/src/views/onboarding/onboarding.api.ts:78 (the theme step, closed in Community)
            $this->actingAs($user)->getJson($url)->assertNotFound();
        }
    }

    /**
     * Community has no plan, so the rest of the onboarding block keeps its defaults – the domain step
     * asks for a domain (a free subdomain of the Engine's sites base among the choices), every project type, no
     * site-name step, no forced install – and no DNS server takes part in the domain verification
     * (`SimpleServiceOnboarding`, `NoServiceDnsEmail`). The DNS help the domain dialogs show is the single server's
     * own (the A record and the `www` CNAME, verified by the A record); the paid answer is the plan's
     * (packages/edition-pro/tests/ClientArea/PlanOnboardingTest).
     */
    public function test_community_keeps_its_onboarding_steps_and_has_no_dns_server(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/onboarding/onboarding-service.ts:26
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('user.services.0.ask_for_domain', true)
            ->assertJsonPath('user.services.0.ask_for_site_name', false)
            ->assertJsonPath('user.services.0.ready_site', false)
            ->assertJsonPath('user.services.0.ask_for_wordpress_version', true)
            ->assertJsonPath('user.services.0.force_install', false)
            ->assertJsonPath('user.services.0.onboarding', [
                'installation_type' => ['wordpress' => true, 'git' => true, 'files' => true, 'go' => true, 'migrations' => true],
                'user_configurable_options' => [],
                'super_quick_post_installation_action' => 'none',
                'super_quick_ask_for_site_name' => false,
                'ask_for_site_name' => false,
                'super_quick_redirect_delay_after_site_creation' => 0,
                'server_allow_domain_transfer' => false,
                'domain_transfer_enabled' => false,
                'can_select_reseller_user' => false,
                'eager_domain_dns_verification_enabled' => false,
                'dns_settings' => [
                    'domain_verification' => 'none',
                    'valid_cname_addresses' => [],
                    'verification_methods' => ['resolve_a_record'],
                    'verification_mode' => 'any',
                    'display_options' => ['a_records'],
                ],
                'domains_blacklist' => [],
                'subdomain_bases' => ['panelalpha.online'],
                'account_config' => ['memory_limit' => 2048],
            ])
            ->assertJsonPath('user.services.0.dns_server', ['enabled' => false, 'nameservers' => []]);
    }

    public function test_guest_home_returns_compatible_app_payload(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home');

        // CA reads: src/frontend/client-area/src/shared/theme/brand-theme.ts:20 (the CA boots the store from the /home payload)
        $response
            ->assertOk()
            ->assertJsonStructure([
                'app' => [
                    'name',
                    'default_language',
                    'languages',
                    'language_flags',
                    'registration_enabled',
                    'integrations' => [
                        'auth',
                    ],
                    'single_server' => [
                        'active',
                    ],
                    'theme' => [
                        'colors',
                        'style',
                        'logo',
                        'darkLogo',
                        'favicon',
                    ],
                ],
            ])
            ->assertJsonMissingPath('user')
            // Single-server default name; set userapp.name to change it.
            ->assertJsonPath('app.name', 'My Server')
            ->assertJsonPath('app.single_server.active', true)
            // The default theme says what the menu shows: users may switch the mode.
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:59 (the StyleManager's switch)
            ->assertJsonPath('app.theme.style', ['disableShadows' => false, 'darkMode' => false, 'allowToChangeMode' => true]);
    }

    /**
     * A visitor who is not signed in gets what the SPA shell, the
     * login and sign-up pages and the first-run wizard read, nothing about
     * the Engine, its tasks and imports, the Hub pairing or the MCP URL. The
     * old panel answered its whole `app` block to anyone
     * (packages/api/app/Http/Controllers/AuthController.php:831-877).
     */
    public function test_guest_home_holds_only_what_the_pages_before_sign_in_read(): void
    {
        $this->configureEngine();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home');

        // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:426 (support_link)
        $response->assertOk()
            ->assertJsonPath('app.hub_login', false)
            ->assertJsonPath('app.integrations', ['auth' => []])
            ->assertJsonPath('app.single_server', ['active' => true, 'wordpress_catalog' => false, 'direct_billing' => false]);
        $this->assertSame([
            'name',
            'default_language',
            'default_date_format',
            'support_link',
            'languages',
            'language_flags',
            'custom_js_header',
            'custom_js_footer',
            'custom_css',
            'registration_enabled',
            'registration_tos',
            'recaptcha_site_key',
            'from_control_panel_registration',
            'integrations',
            'edition',
            'community_panel',
            'single_server',
            'project_templates',
            'resellers',
            'hub_login',
            'theme',
            'branding_enabled',
            'demo_mode',
            'setup_required',
            'setup_blocked',
            'setup_url',
            'capabilities',
        ], array_keys($response->json('app')));
    }

    /**
     * The signed-in user gets the rest of the `app` block.
     */
    public function test_authenticated_home_adds_the_engine_hub_and_integration_fields(): void
    {
        $this->configureEngine();
        config(['app.url' => 'https://panel.example.com']);
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:86 (has_running_tasks, has_uncompleted_imports)
            ->assertJsonPath('app.single_server', [
                'active' => true,
                'wordpress_catalog' => false,
                'direct_billing' => false,
                'server_id' => null,
                'has_running_tasks' => false,
                'has_uncompleted_imports' => false,
            ])
            ->assertJsonPath('app.hub_login', false)
            ->assertJsonPath('app.hub_paired', false)
            ->assertJsonPath('app.mcp_url', 'https://panel.example.com/mcp')
            ->assertJsonPath('app.integrations', [
                'auth' => [],
                'report_provider_enabled' => true,
                'google_analytics_enabled' => false,
                'preview_site_provider_enabled' => false,
                'atarim_enabled' => false,
            ])
            ->assertJsonPath('app.billing_enabled', false)
            // v1 has no beta mode: no `beta_mode` (old `Setting::isAppBetaMode()`).
            ->assertJsonMissingPath('app.beta_mode')
            ->assertJsonPath('app.page_speed_enabled', false)
            ->assertJsonStructure(['app' => ['documentation_link', 'order_custom_ssl_certificate_link'], 'user']);
    }

    /**
     * A paid panel with Google Analytics set up tells the Client Area, so the
     * Advanced menu shows the entry.
     */
    public function test_a_google_analytics_integration_turns_the_flag_on(): void
    {
        $this->configureEngine();
        $this->app->instance(GoogleAnalyticsStatus::class, new class implements GoogleAnalyticsStatus
        {
            public function enabled(): bool
            {
                return true;
            }
        });
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/projects/project/general/GeneralView.vue:218 (the old reader of `integrations.report_provider_enabled`, which stays true). `google_analytics_enabled` is a new key: the old panel had no Google Analytics entry; the reader is src/views/projects/project/advanced/AdvancedPagesSidebar.vue in the rewritten client area.
            ->assertJsonPath('app.integrations.google_analytics_enabled', true)
            ->assertJsonPath('app.integrations.report_provider_enabled', true);
    }

    /**
     * The archive dialogs ("Upload new version", the status-issue upload, the
     * files wizard) refuse a file over the panel's upload limit before the
     * browser sends it, so the answer carries the bytes entrypoint.sh also
     * writes into PHP's `upload_max_filesize` and nginx's
     * `client_max_body_size` (the config key the file manager reports too).
     */
    public function test_home_carries_the_panel_upload_limit_to_signed_in_users(): void
    {
        config(['client-area.upload_max_bytes' => 5242880]);
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/files/upload-limit.ts:16 (app.upload_max_bytes, the upload dialogs' limit)
            ->assertJsonPath('app.upload_max_bytes', 5242880);
    }

    /** A guest reads no upload limit: the dialogs live behind the sign-in. */
    public function test_guest_home_carries_no_upload_limit(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (the guest app block stops at setup_required)
            ->assertJsonMissingPath('app.upload_max_bytes');
    }

    /**
     * A guest's `/home` asks nothing of the Engine and, besides the
     * settings map (loaded here by configureEngine()), reads only whether a
     * user exists (the wizard's `setup_required`): no applications, sync
     * state, tasks or imports.
     */
    public function test_guest_home_runs_one_query_and_no_engine_call(): void
    {
        $this->configureEngine();
        Http::fake();

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')->assertOk();

        Http::assertNothingSent();
        $this->assertSame([
            'select exists(select * from "users") as "exists"',
        ], $queries);
    }

    public function test_guest_home_flags_setup_required_while_there_is_no_user(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', true);
    }

    public function test_guest_home_keeps_the_wizard_closed_after_a_failed_first_user_creation(): void
    {
        $this->markFirstUserCreationFailed();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home');
        $response->assertOk();
        // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
        $response->assertJsonPath('app.setup_required', false);
        // The login page shows the repair notice (src/frontend/client-area/src/views/auth/LoginView.vue).
        $this->assertTrue($response->json('app.setup_blocked'));
    }

    public function test_guest_home_is_not_blocked_after_the_operator_created_the_account(): void
    {
        $this->markFirstUserCreationFailed();
        User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->getJson('/api/home');
        $response->assertOk();
        $this->assertFalse($response->json('app.setup_blocked'));
    }

    public function test_guest_home_does_not_flag_setup_once_a_user_exists(): void
    {
        User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', false);
    }

    /**
     * The Community panel is set up in the Client Area's own wizard
     * (`setup_required`), so it names no other setup address.
     */
    public function test_the_community_panel_is_set_up_in_its_own_wizard(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', true)
            ->assertJsonPath('app.setup_url', null);
    }

    /**
     * A paid panel is set up in its Admin Area, whose wizard creates the
     * administrator and the first user. Before a user exists the Client
     * Area's login page has nobody who can sign in, so the guest `/home`
     * names the Admin Area as the panel's setup (`app.setup_url`), never
     * the Client Area's own wizard (`setup_required` stays false).
     */
    public function test_a_paid_panel_without_a_user_sends_the_visitor_to_the_admin_area(): void
    {
        $this->bindMultiUserEdition([]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', false)
            ->assertJsonPath('app.community_panel', false)
            ->assertJsonPath('app.setup_url', '/admin/');
    }

    public function test_a_paid_panel_with_a_user_keeps_its_client_login(): void
    {
        $this->bindMultiUserEdition([]);
        User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', false)
            ->assertJsonPath('app.setup_url', null);
    }

    /**
     * The install makes the single-server default client before any
     * administrator: while the Admin Area says its setup is owed, the guest
     * `/home` sends the visitor there although a client user exists; once an
     * administrator exists the login stays.
     */
    public function test_a_paid_panel_without_an_administrator_sends_the_visitor_to_the_admin_area(): void
    {
        $this->bindMultiUserEdition([]);
        User::factory()->create();
        $setup = new class implements AdminSetup
        {
            public ?bool $required = true;

            public function required(): ?bool
            {
                return $this->required;
            }
        };
        $this->app->instance(AdminSetup::class, $setup);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', false)
            ->assertJsonPath('app.setup_url', '/admin/');

        $setup->required = false;
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/setup-guard.ts:62 (the setup fields of app)
            ->assertJsonPath('app.setup_url', null);
    }

    /**
     * With sign-up on a visitor can make an account in the Client Area, so
     * a paid panel without users still keeps its login and sign-up pages.
     */
    public function test_a_paid_panel_with_sign_up_keeps_its_client_login(): void
    {
        $this->bindMultiUserEdition([]);
        $this->app->instance(HomeBillingFlags::class, new class implements HomeBillingFlags
        {
            public function flags(): array
            {
                return [
                    'billing_enabled' => true,
                    'registration_enabled' => true,
                    'registration_tos' => null,
                    'recaptcha_site_key' => null,
                    'from_control_panel_registration' => ['tos' => null],
                ];
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:426 (registration_enabled)
            ->assertJsonPath('app.registration_enabled', true)
            // CA reads: src/frontend/client-area/src/app/router/setup-guard.ts:62 (the setup fields of app)
            ->assertJsonPath('app.setup_url', null);
    }

    /**
     * The Community panel (community in single-user mode): the Client Area
     * shows its Tasks and Settings pages and hides the Admin Area link and the
     * "Full server management" button (`app.community_panel`).
     */
    public function test_home_marks_the_community_panel_for_guests_and_users(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (app.community_panel)
            ->assertJsonPath('app.community_panel', true)
            // The edition the Client Area reads first.
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (app.community_panel, now derived from app.edition)
            ->assertJsonPath('app.edition', PanelEdition::COMMUNITY);

        $this->actingAs(User::factory()->create());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (app.community_panel)
            ->assertJsonPath('app.community_panel', true)
            ->assertJsonPath('app.edition', PanelEdition::COMMUNITY)
            // CA reads: src/frontend/client-area/src/app/shell/navbar/admin-menu-rules.ts:26 (app.single_server.active: Community is single-server)
            ->assertJsonPath('app.single_server.active', true)
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:37 (user.is_ss_default)
            ->assertJsonPath('user.is_ss_default', true);
    }

    /**
     * Outside single-user mode the Community pages answer 404, so the Client Area
     * must not offer them.
     */
    public function test_home_is_not_the_community_panel_outside_single_user_mode(): void
    {
        $this->bindMultiUserEdition([]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (app.community_panel)
            ->assertJsonPath('app.community_panel', false)
            // No paid binding names the edition here: the controller's default
            // answers the legacy single-server name (DefaultPanelEdition).
            ->assertJsonPath('app.edition', PanelEdition::SINGLE_SERVER)
            ->assertJsonPath('app.single_server.active', true);
    }

    /**
     * `/home` names the edition once and derives the old keys
     * from it, so a multi-server edition gets the old MSE's
     * `single_server.active = false` (v1 sent `true` in every edition) and no
     * single-server default user.
     */
    public function test_home_derives_the_old_edition_keys_from_the_edition(): void
    {
        $this->app->instance(PanelEdition::class, new class implements PanelEdition
        {
            public function edition(): string
            {
                return self::MULTI_SERVER_BUSINESS;
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (app.community_panel)
            ->assertJsonPath('app.edition', PanelEdition::MULTI_SERVER_BUSINESS)
            ->assertJsonPath('app.community_panel', false)
            ->assertJsonPath('app.single_server.active', false);

        $this->actingAs(User::factory()->create());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:37 (app.single_server.active)
            ->assertJsonPath('app.edition', PanelEdition::MULTI_SERVER_BUSINESS)
            ->assertJsonPath('app.single_server.active', false)
            ->assertJsonPath('user.is_ss_default', false);
    }

    /**
     * `app.edition` names the edition the panel runs: a paid Multi image whose
     * licence does not cover it runs as Community, while the panel keeps its
     * mode and its multi-user Client Area.
     */
    public function test_home_names_the_running_edition_and_keeps_the_panels_mode(): void
    {
        $this->app->instance(PanelEdition::class, new class implements PanelEdition
        {
            public function edition(): string
            {
                return self::MULTI_SERVER;
            }
        });
        $this->app->instance(RunningEdition::class, new class implements RunningEdition
        {
            public function running(): string
            {
                return PanelEdition::COMMUNITY;
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:121 (app.community_panel), src/shared/session/edition.ts:13 (app.edition)
            ->assertJsonPath('app.edition', PanelEdition::COMMUNITY)
            ->assertJsonPath('app.community_panel', false)
            ->assertJsonPath('app.single_server.active', false);

        $this->actingAs(User::factory()->create());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/shell/navbar/admin-menu-rules.ts:26 (app.single_server.active), src/shared/session/edition.ts:13 (app.edition)
            ->assertJsonPath('app.edition', PanelEdition::COMMUNITY)
            ->assertJsonPath('app.community_panel', false)
            ->assertJsonPath('app.single_server.active', false);
    }

    /**
     * The panel's version is the Community owner's to see (Settings); a guest
     * and a panel with several users do not get it.
     */
    public function test_home_gives_the_panel_version_to_the_community_owner_only(): void
    {
        config(['system.version' => '2.0.0-test']);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $guest = $this->getJson('/api/home')->assertOk();
        $this->assertArrayNotHasKey('version', (array) $guest->json('app'));

        $this->actingAs(User::factory()->create());
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:18 (the /home payload)
            ->assertJsonPath('app.version', '2.0.0-test');

        $this->bindMultiUserEdition([]);
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:18 (the /home payload)
            ->assertJsonPath('app.version', null);
    }

    /**
     * `user.hosting` names the pages of the My Server frame the panel offers,
     * so the Client Area gates its routes and menu on it and never on the
     * edition: Usage and the all-projects Containers page on a panel that is
     * one server, and the DNS and e-mail pages while a service has those
     * servers. Files, domains, FTP, SFTP, databases and cron are sections of
     * a project's Advanced tab in every edition, not pages of this frame.
     */
    public function test_home_lists_the_my_server_pages(): void
    {
        $user = User::factory()->create();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:45 (the pages the panel offers)
            ->assertJsonPath('user.hosting', ['pages' => ['usage', 'containers'], 'service_switcher' => false]);
    }

    /**
     * Usage is offered only with `capabilities.server_metrics`, which a paid
     * edition turns off for its clients: they share the server.
     */
    public function test_usage_follows_the_server_metrics_capability(): void
    {
        $user = User::factory()->create();
        $this->app->instance(ClientAreaCapabilities::class, new class implements ClientAreaCapabilities
        {
            public function capabilities(?PanelUser $user, array $app): array
            {
                return [...Capability::community(), Capability::SERVER_METRICS => false];
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:45 (the pages the panel offers)
            ->assertJsonPath('user.hosting', ['pages' => ['containers'], 'service_switcher' => false]);
    }

    /**
     * A multi-server panel has no one server to graph, so its frame has no
     * Usage; it keeps the Containers page and gets the DNS and e-mail pages
     * of a service with DNS and e-mail servers. The old multi-server pages
     * (Summary, Domains, FTP, SFTP, Databases, Cron, File manager) are not
     * offered: the Client Area is the Community one in every edition.
     */
    public function test_a_multi_server_panel_offers_the_same_frame_without_usage(): void
    {
        $user = User::factory()->create();
        $this->app->instance(PanelEdition::class, new class implements PanelEdition
        {
            public function edition(): string
            {
                return self::MULTI_SERVER_BUSINESS;
            }
        });
        // A service with a DNS server (and DNS management on its plan) and an e-mail server.
        $this->app->instance(ServiceDnsEmail::class, new class implements ServiceDnsEmail
        {
            public function serviceFields(HostingService $service): array
            {
                return ['dns_management_enabled' => true, 'dns_server_enabled' => true, 'dns_server_internal' => false, 'dns_server_type' => 'powerdns', 'email_server_enabled' => true, 'email_server_internal' => false, 'email_server_type' => 'mailcow'];
            }

            public function projectFields(Application $application, HostingService $service): array
            {
                return (new NoServiceDnsEmail)->projectFields($application, $service);
            }

            public function dnsServer(HostingService $service): array
            {
                return ['enabled' => true, 'nameservers' => ['ns1.example.com']];
            }

            public function servicePrivileges(Authenticatable $user, HostingService $service, array $applications, array $privileges): array
            {
                return $privileges;
            }
        });

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs($user)->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/shared/session/home-access.ts:45 (the pages the panel offers)
            ->assertJsonPath('user.hosting', [
                'pages' => ['containers', 'dns', 'email-addresses', 'email-forwarders'],
                // One service: nothing to switch between.
                'service_switcher' => false,
            ]);
    }

    public function test_authenticated_home_never_flags_setup(): void
    {
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/app/router/paid-pages.ts:107 (app.setup_required)
            ->assertJsonPath('app.setup_required', false);
    }

    /**
     * The marker the entrypoint writes when the first-user variables could not
     * create the account (config default `storage_path('first-user-creation-failed')`).
     */
    private function markFirstUserCreationFailed(): void
    {
        $marker = storage_path('framework/testing/first-user-failed-'.bin2hex(random_bytes(4)));
        config(['community.first_user_failed_marker' => $marker]);
        file_put_contents($marker, '');
        $this->beforeApplicationDestroyed(fn () => @unlink($marker));
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function dateFormats(): array
    {
        return [
            'nothing stored' => [null, 'YYYY-MM-DD'],
            'legacy php format' => ['Y-m-d', 'YYYY-MM-DD'],
            'a valid option' => ['DD.MM.YYYY', 'DD.MM.YYYY'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dateFormats')]
    public function test_home_serves_a_valid_moment_style_date_format(?string $stored, string $expected): void
    {
        if ($stored !== null) {
            Setting::set('userapp.default-date-format', $stored);
        }

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/wizard/wizard.api.ts:17 (the store keeps app.default_date_format from /home)
            ->assertJsonPath('app.default_date_format', $expected);
    }

    public function test_the_order_and_unsuspend_links_come_from_the_settings(): void
    {
        $this->bindPlan([PlanFeature::MULTIPLE_SERVICES]);
        $this->actingAs(User::factory()->create());

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingLimitModal.vue:107 (order_service_link)
            ->assertJsonPath('user.order_service_link', null)
            // CA reads: src/frontend/client-area/src/views/projects/InstanceItem.vue:440 (service_unsuspend_link)
            ->assertJsonPath('user.service_unsuspend_link', null)
            // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:527 (order_domain_link)
            ->assertJsonPath('user.order_domain_link', null);

        Setting::set('system.order-service-link', 'https://shop.example.com/order');
        Setting::set('system.unsuspend-service-link', 'https://shop.example.com/unsuspend');
        Setting::set('system.order-domain-link', 'https://shop.example.com/domain');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingLimitModal.vue:107 (order_service_link)
            ->assertJsonPath('user.order_service_link', 'https://shop.example.com/order')
            // CA reads: src/frontend/client-area/src/views/projects/InstanceItem.vue:440 (service_unsuspend_link)
            ->assertJsonPath('user.service_unsuspend_link', 'https://shop.example.com/unsuspend')
            // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:527 (order_domain_link)
            ->assertJsonPath('user.order_domain_link', 'https://shop.example.com/domain');

        Setting::set('system.order-service-link', '');

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingLimitModal.vue:107 (order_service_link)
        $this->getJson('/api/home')->assertJsonPath('user.order_service_link', null);
    }

    public function test_the_order_and_unsuspend_links_do_not_reach_clients_without_multiple_services(): void
    {
        // A single-user plan (Pro, Community) hides these fields in the Admin Area,
        // so a link stored before a plan change does not reach clients.
        Setting::set('system.order-service-link', 'https://shop.example.com/order');
        Setting::set('system.unsuspend-service-link', 'https://shop.example.com/unsuspend');
        Setting::set('system.order-domain-link', 'https://shop.example.com/domain');
        $this->bindPlan([]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingLimitModal.vue:107 (order_service_link)
            ->assertJsonPath('user.order_service_link', null)
            // CA reads: src/frontend/client-area/src/views/projects/InstanceItem.vue:440 (service_unsuspend_link)
            ->assertJsonPath('user.service_unsuspend_link', null)
            // CA reads: src/frontend/client-area/src/views/projects/project/topbar/SetYourDomainModal.vue:527 (order_domain_link)
            ->assertJsonPath('user.order_domain_link', null);
    }

    public function test_the_support_link_does_not_reach_clients_without_multiple_services(): void
    {
        Setting::set('system.support-link', 'https://help.example.com');
        $this->bindPlan([]);

        // A single-user plan (Pro, Community): no support link, for a guest.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/shell/navbar/user-menu-rules.ts:83 (support_link)
        $this->getJson('/api/home')->assertOk()->assertJsonPath('app.support_link', null);
    }

    public function test_the_support_link_reaches_clients_with_multiple_services(): void
    {
        Setting::set('system.support-link', 'https://help.example.com');
        $this->bindPlan([PlanFeature::MULTIPLE_SERVICES]);

        // A Business plan (Single Server Business, Multi): the stored link, for a guest.
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/shell/navbar/user-menu-rules.ts:83 (support_link)
        $this->getJson('/api/home')->assertOk()->assertJsonPath('app.support_link', 'https://help.example.com');
    }

    public function test_the_support_link_follows_the_plan_for_a_signed_in_user(): void
    {
        Setting::set('system.support-link', 'https://help.example.com');
        $this->bindPlan([]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/shell/navbar/user-menu-rules.ts:83 (support_link)
        $this->actingAs(User::factory()->create())->getJson('/api/home')->assertOk()->assertJsonPath('app.support_link', null);
    }

    public function test_the_support_link_reaches_a_signed_in_user_with_multiple_services(): void
    {
        Setting::set('system.support-link', 'https://help.example.com');
        $this->bindPlan([PlanFeature::MULTIPLE_SERVICES]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/shell/navbar/user-menu-rules.ts:83 (support_link)
        $this->actingAs(User::factory()->create())->getJson('/api/home')->assertOk()->assertJsonPath('app.support_link', 'https://help.example.com');
    }

    /**
     * Without the BRANDING feature (Pro, Community) the client gets the default look and no custom code.
     */
    public function test_without_branding_the_home_sends_the_default_theme_and_no_custom_code(): void
    {
        $this->saveBranding();
        $this->bindPlan([PlanFeature::MULTIPLE_SERVICES]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $guest = $this->getJson('/api/home')->assertOk();
        $this->assertNoBranding($guest->json('app'));

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $user = $this->actingAs(User::factory()->create())->getJson('/api/home')->assertOk();
        $this->assertNoBranding($user->json('app'));
        // Not branding: the panel name stays.
        // CA reads: src/frontend/client-area/src/app/router/ai-console-guard.ts:18 (app.name, the page title)
        $user->assertJsonPath('app.name', 'Acme Panel');
    }

    /**
     * Community (the default test plan) has no BRANDING either.
     */
    public function test_the_community_plan_has_no_branding(): void
    {
        $this->saveBranding();

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $this->assertNoBranding($this->getJson('/api/home')->assertOk()->json('app'));
    }

    /**
     * Every edition reports the plan's Business locks under the Admin Area
     * `/home`'s names (`single_server.wordpress_catalog`,
     * `single_server.direct_billing`, `project_templates`, `resellers`,
     * `branding_enabled`); Community, whose plan offers none of them,
     * reports each one locked instead of leaving it out. The edition itself
     * stays `app.edition`.
     */
    public function test_community_reports_every_business_lock_as_locked(): void
    {
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $guest = $this->getJson('/api/home')->assertOk();
        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $user = $this->actingAs(User::factory()->create())->getJson('/api/home')->assertOk();

        foreach ([$guest, $user] as $response) {
            // CA reads: src/frontend/client-area/src/views/account/settings/SettingsView.vue:614 (the CA boots the store from the /home payload; no CA reader of the locks yet)
            $response->assertJsonPath('app.edition', PanelEdition::COMMUNITY)
                ->assertJsonPath('app.single_server.wordpress_catalog', false)
                ->assertJsonPath('app.single_server.direct_billing', false)
                ->assertJsonPath('app.project_templates', false)
                ->assertJsonPath('app.resellers', false)
                ->assertJsonPath('app.branding_enabled', false);
        }
    }

    /**
     * The locks follow the plan, not the edition that boots: Single Server
     * Business opens all but resellers, which only Multi Server Business has.
     *
     * @return array<string, array{0: list<string>, 1: array<string, bool>}>
     */
    public static function businessLockPlans(): array
    {
        $locks = static fn (bool $catalog, bool $billing, bool $templates, bool $resellers, bool $branding): array => [
            'app.single_server.wordpress_catalog' => $catalog,
            'app.single_server.direct_billing' => $billing,
            'app.project_templates' => $templates,
            'app.resellers' => $resellers,
            'app.branding_enabled' => $branding,
        ];

        return [
            'single-server-pro' => [PlanFeature::TABLE[LicenceType::PRO], $locks(false, false, false, false, false)],
            'single-server-business' => [PlanFeature::TABLE[LicenceType::BUSINESS], $locks(true, true, true, false, true)],
            'multi-server-business' => [PlanFeature::TABLE[LicenceType::MULTI_SERVER_BUSINESS], $locks(true, true, true, true, true)],
        ];
    }

    /**
     * @param  list<string>  $features
     * @param  array<string, bool>  $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('businessLockPlans')]
    public function test_the_business_locks_follow_the_plan(array $features, array $expected): void
    {
        $this->bindPlan($features);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        $response = $this->actingAs(User::factory()->create())->getJson('/api/home')->assertOk();

        foreach ($expected as $path => $value) {
            // CA reads: src/frontend/client-area/src/shared/session/session.api.ts:247 (the CA boots the store from the /home payload; no CA reader of the locks yet)
            $response->assertJsonPath($path, $value);
        }
    }

    public function test_with_branding_the_saved_theme_and_custom_code_reach_clients(): void
    {
        $this->saveBranding();
        $this->bindPlan([PlanFeature::BRANDING]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        foreach ([$this->getJson('/api/home'), $this->actingAs(User::factory()->create())->getJson('/api/home')] as $response) {
            // CA reads: src/frontend/client-area/src/app/shell/app-head.ts:37 (app.branding_enabled: the CA boots the store from the /home payload; no CA reader yet)
            $response->assertOk()
                ->assertJsonPath('app.branding_enabled', true)
                ->assertJsonPath('app.theme.colors.base', '#112233')
                ->assertJsonPath('app.custom_js_header', '/* header */')
                ->assertJsonPath('app.custom_js_footer', '/* footer */')
                ->assertJsonPath('app.custom_css', 'body { color: red; }');
        }
    }

    public function test_without_branding_a_reseller_theme_is_replaced_but_reseller_settings_stay(): void
    {
        $this->app->instance(HomeResellerBranding::class, new class implements HomeResellerBranding {
            public function forUser(Authenticatable $user, array $app): array
            {
                $app['theme'] = ['colors' => ['base' => '#AA0000'], 'style' => ['darkMode' => false]];

                return ['app' => $app, 'reseller_settings' => ['company' => 'Reseller Ltd']];
            }
        });
        $this->bindPlan([]);

        // CA: src/frontend/client-area/src/shared/session/session.api.ts:247
        // CA reads: src/frontend/client-area/src/app/shell/navbar/navbar-rules.ts:23 (app.theme.colors)
        $this->actingAs(User::factory()->create())->getJson('/api/home')
            ->assertOk()
            ->assertJsonPath('app.theme.colors.base', '#07C07E')
            ->assertJsonPath('app.branding_enabled', false)
            ->assertJsonPath('user.reseller_settings', ['company' => 'Reseller Ltd']);
    }

    private function saveBranding(): void
    {
        Setting::set('userapp.name', 'Acme Panel');
        Setting::set('userapp.branding', json_encode([
            'colors' => ['base' => '#112233'],
            'style' => ['darkMode' => false],
        ]));
        Setting::set('userapp.custom-js-header', '/* header */');
        Setting::set('userapp.custom-js-footer', '/* footer */');
        Setting::set('userapp.custom-css', 'body { color: red; }');
    }

    /**
     * @param  array<string, mixed>  $app
     */
    private function assertNoBranding(array $app): void
    {
        $this->assertSame('#07C07E', $app['theme']['colors']['base']);
        $this->assertNull($app['custom_js_header']);
        $this->assertNull($app['custom_js_footer']);
        $this->assertNull($app['custom_css']);
        $this->assertFalse($app['branding_enabled']);
    }

    /**
     * Bind a plan before the first request: the route keeps its controller, and so its payload, after that.
     *
     * @param  list<string>  $features  the granted PlanFeature constants
     */
    private function bindPlan(array $features): void
    {
        $this->app->instance(PlanFeatures::class, new class($features) implements PlanFeatures {
            /** @param list<string> $features */
            public function __construct(private readonly array $features) {}

            public function plan(): string
            {
                return 'fake';
            }

            public function has(string $feature): bool
            {
                return in_array($feature, $this->features, true);
            }
        });
        $this->app->forgetInstance(\App\Support\HomePayload::class);
    }
}

<?php

namespace PanelAlpha\ClientArea\Access;

use PanelAlpha\ClientArea\Contracts\LicenceType;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;

/**
 * The plan-dependent features and the table of what each plan offers
 * ({@see PlanFeatures}). Moving a feature between plans is a change to
 * {@see self::TABLE} alone; `PlanFeatureTableTest` pins it.
 *
 * Most rows port a licence check of the old panel (`SystemSetting::isAppSingleServer()`,
 * `getLicenseType()`, the tier rules of `Plan`). New rules: MULTIPLE_CLIENTS,
 * BRANDING, WORDPRESS_CATALOG, DIRECT_BILLING, PROJECT_TEMPLATES, EXTENDIFY,
 * TEN_WEB and PROJECT_SCOPED_KEYS.
 *
 * Business is a plan, not a build: it is sold for one server and for several,
 * so a Business feature is a row of both, never decided by the booted edition.
 */
final class PlanFeature
{
    /**
     * Multi-server mode: several Engines, the multi-server Admin Area menus and
     * the Hub's `multi` product. Without it the panel is the old single-server
     * edition – one Engine with a default plan, user and service, and the
     * licence's project limit.
     */
    public const string MULTI_SERVER = 'multi_server';

    /**
     * More than one client account: the Admin Area's Add user and Quick Add,
     * and a second client by sign-up, social sign-up or restore from the
     * archive. Pro, Business and Multi; Pro has one plan, so every Pro client's
     * service is on that plan.
     */
    public const string MULTIPLE_CLIENTS = 'multiple_clients';

    /**
     * The Business marker of a single server (Single Server Business and
     * Multi): Bulk Migration and the client links only Business can edit
     * (order, unsuspend, support). It limits neither client accounts nor the
     * number of services.
     */
    public const string MULTIPLE_SERVICES = 'multiple_services';

    /**
     * More than one plan (old `Plan::canCreateAnotherPlan()`).
     */
    public const string MULTIPLE_PLANS = 'multiple_plans';

    /**
     * A plan's domains settings may be changed (old
     * `Plan::assertCanUpdateDomainsSettings()`).
     */
    public const string PLAN_DOMAIN_SETTINGS = 'plan_domain_settings';

    /**
     * "Sign in with PanelAlpha" into the Admin Area (none in
     * multi-server mode).
     */
    public const string ADMIN_HUB_LOGIN = 'admin_hub_login';

    /**
     * Branding of the Client Area: the saved theme, logo and custom code reach
     * clients (Business and Multi; Pro and Community show the default look).
     */
    public const string BRANDING = 'branding';

    /**
     * The Admin Area's "WP Plugins & Themes": packages, theme categories and
     * custom plugin and theme uploads. Pro keeps the stored data but cannot
     * change it.
     */
    public const string WORDPRESS_CATALOG = 'wordpress_catalog';

    /**
     * The Admin Area's "Direct Billing" (background billing in code): the
     * billing system, trial sign-up and the billing jobs. Pro keeps the stored
     * settings, but billing has no effect and cannot be changed.
     */
    public const string DIRECT_BILLING = 'direct_billing';

    /**
     * Project templates: Save as Template, the template list, a new project
     * or a site made from a template, a plan's template and the template
     * store. Pro keeps the stored templates, but lists none and makes nothing
     * from them.
     */
    public const string PROJECT_TEMPLATES = 'project_templates';

    /**
     * Extendify, the plan's AI onboarding solution: its integration and a
     * plan that applies it to a new site. Pro keeps the stored integration and
     * plan choice, but applies nothing from them and cannot change them.
     */
    public const string EXTENDIFY = 'extendify';

    /**
     * 10Web, the plan's AI website builder onboarding solution: its
     * integration and a plan that applies it to a new site. Pro cannot pick it
     * or change its integration and a new site gets nothing from it, but a site
     * 10Web already serves keeps working (limits, editor, delete).
     */
    public const string TEN_WEB = 'ten_web';

    /**
     * Project monitoring: the scheduled uptime checks with their incidents,
     * the Lighthouse speed history and each project's resource history
     * against its limits. Every paid plan; Community's
     * Monitoring is visitor analytics only.
     */
    public const string MONITORING = 'monitoring';

    /**
     * An API or MCP key limited to some projects (`projects` when the key is
     * made). Without it a new key reaches every project; keys made before
     * keep their limit.
     */
    public const string PROJECT_SCOPED_KEYS = 'project_scoped_keys';

    /**
     * @var list<string>
     */
    public const array ALL = [
        self::MULTI_SERVER,
        self::MULTIPLE_CLIENTS,
        self::MULTIPLE_SERVICES,
        self::MULTIPLE_PLANS,
        self::PLAN_DOMAIN_SETTINGS,
        self::ADMIN_HUB_LOGIN,
        self::BRANDING,
        self::WORDPRESS_CATALOG,
        self::DIRECT_BILLING,
        self::PROJECT_TEMPLATES,
        self::EXTENDIFY,
        self::TEN_WEB,
        self::MONITORING,
        self::PROJECT_SCOPED_KEYS,
    ];

    /**
     * What each plan offers. Community lists only the keys limited to some
     * projects: its other Client Area features are the controller's and
     * `community`'s, installed only there. The licence types
     * ({@see LicenceType}) are the paid build's plans; its `single-server-community`
     * row is a paid image's tier without a paid licence (1.x tier 1).
     *
     * @var array<string, list<string>>
     */
    public const array TABLE = [
        PlanFeatures::COMMUNITY => [
            self::PROJECT_SCOPED_KEYS,
        ],
        LicenceType::COMMUNITY => [
            self::ADMIN_HUB_LOGIN,
            self::MONITORING,
            self::PROJECT_SCOPED_KEYS,
        ],
        LicenceType::PRO => [
            self::MULTIPLE_CLIENTS,
            self::ADMIN_HUB_LOGIN,
            self::MONITORING,
            self::PROJECT_SCOPED_KEYS,
        ],
        LicenceType::BUSINESS => [
            self::MULTIPLE_CLIENTS,
            self::MULTIPLE_SERVICES,
            self::MULTIPLE_PLANS,
            self::PLAN_DOMAIN_SETTINGS,
            self::ADMIN_HUB_LOGIN,
            self::BRANDING,
            self::WORDPRESS_CATALOG,
            self::DIRECT_BILLING,
            self::PROJECT_TEMPLATES,
            self::EXTENDIFY,
            self::TEN_WEB,
            self::MONITORING,
            self::PROJECT_SCOPED_KEYS,
        ],
        LicenceType::MULTI_SERVER_BUSINESS => [
            self::MULTI_SERVER,
            self::MULTIPLE_CLIENTS,
            self::MULTIPLE_SERVICES,
            self::MULTIPLE_PLANS,
            self::PLAN_DOMAIN_SETTINGS,
            self::BRANDING,
            self::WORDPRESS_CATALOG,
            self::DIRECT_BILLING,
            self::PROJECT_TEMPLATES,
            self::EXTENDIFY,
            self::TEN_WEB,
            self::MONITORING,
            self::PROJECT_SCOPED_KEYS,
        ],
    ];

    /**
     * Whether the plan offers the feature; an unknown plan offers nothing.
     */
    public static function offers(string $plan, string $feature): bool
    {
        return in_array($feature, self::TABLE[$plan] ?? [], true);
    }
}

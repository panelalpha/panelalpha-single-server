<?php

namespace PanelAlpha\ClientArea\Contracts;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Services\HostingService;

/**
 * How a service's plan sets up the onboarding (old `Plan` onboarding methods):
 * the `/home` service keys the wizard is gated by (store/store.js:13-28,
 * mixins/Onboarding/SelectedServiceMixin.js:1-103), the install mode, the
 * themes the plan removes, and the domain, site name and project types the
 * steps accept. Community has no plans and answers the simple onboarding.
 */
interface ServiceOnboarding
{
    public const string SIMPLE = 'simple';

    public const string ADVANCED = 'advanced';

    public const string LEGACY_QUICK = 'legacy_quick';

    /** The project types the onboarding creates (old `allowsInstallationType()`, `allowsMigrations()`). */
    public const string TYPE_WORDPRESS = 'wordpress';

    public const string TYPE_GIT = 'git';

    public const string TYPE_FILES = 'files';

    public const string TYPE_MIGRATIONS = 'migrations';

    /**
     * The normalized onboarding mode (old `getWordpressOnboardingMode()`).
     *
     * @return self::SIMPLE|self::ADVANCED|self::LEGACY_QUICK
     */
    public function mode(HostingService $service): string;

    /**
     * The `/home` `user.services[]` keys that come from the plan.
     * `onboarding.subdomain_bases` null means "the Engine's sites base domain"
     * (Community's answer, which the host reads from the Engine).
     *
     * @return array{install_method: mixed, onboarding_mode: string, ask_for_domain: bool, ask_for_site_name: bool, ask_for_wordpress_version: bool, force_install: bool, choose_theme: bool, standard_fields: array<string, mixed>, plan_default_theme: mixed, quick_allow_to_choose_themes: mixed, is_installed_from_template: bool, standard_force_template: bool, onboarding: array{installation_type: array<string, bool>, user_configurable_options: list<mixed>, super_quick_post_installation_action: mixed, super_quick_ask_for_site_name: bool, ask_for_site_name: bool, super_quick_redirect_delay_after_site_creation: mixed, server_allow_domain_transfer: bool, domain_transfer_enabled: bool, can_select_reseller_user: bool, eager_domain_dns_verification_enabled: bool, dns_settings: array<string, mixed>, domains_blacklist: list<mixed>, subdomain_bases: list<string>|null, account_config: mixed}}
     */
    public function homeFields(HostingService $service): array;

    /**
     * The wordpress.org theme slugs the plan removes, which the onboarding
     * theme browser leaves out (old `Plan::getThemesToUninstall()`).
     *
     * @return list<string>
     */
    public function blockedThemes(HostingService $service): array;

    /**
     * The domain the onboarding's domain step gives a site whose user was not
     * asked for one (old `Plan::generateSubdomainForQuickInstall()`): a subdomain of the plan's
     * base, or null when the Engine allocates the domain (the old
     * panelalpha.online / sslip fallbacks). Only asked when `homeFields()`'s
     * `ask_for_domain` is false.
     */
    public function generatedDomain(HostingService $service, ?string $siteName): ?string;

    /**
     * Whether the plan's domain and subdomain blacklists let the onboarding
     * use the domain.
     */
    public function allowsDomain(HostingService $service, string $domain): bool;

    /**
     * The WordPress site name the install uses: the sent name, a generated one,
     * or null for the 1.x default (the domain).
     *
     * @param  list<string>  $taken  the site names the user's projects carry
     *
     * @throws ValidationException the plan asks for a name and none was sent
     */
    public function siteName(HostingService $service, ?string $name, array $taken): ?string;

    /**
     * Whether the plan allows creating a project of the type (old
     * `Plan::allowsInstallationType()` / `allowsMigrations()`).
     *
     * @param  self::TYPE_*  $type
     */
    public function allowsProjectType(HostingService $service, string $type): bool;

    /**
     * Whether the plan's onboarding hands a new site over to an external
     * WordPress site builder (old `Plan::hasExternalWordPressBuilder()`): the
     * project's `plan_settings.onboarding.has_external_wordpress_builder`,
     * which gives the Client Area's super-quick progress its builder wording.
     */
    public function hasExternalWordPressBuilder(HostingService $service): bool;
}

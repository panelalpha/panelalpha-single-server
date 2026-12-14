import type { HomeCapabilities } from '../../src/shared/session/capabilities'
import { readFileSync } from 'node:fs'
import { COMMUNITY_CAPABILITIES, DEMO_CAPABILITIES, MULTI_SERVER_CAPABILITIES, SINGLE_SERVER_CAPABILITIES } from '../../src/shared/session/capabilities.fixtures'

// The `/home` a signed-in user gets on each edition of the panel, built the way the backend builds it, so the edition matrix
// (`e2e/editions/*.spec.ts`) runs the same Community screens against every panel's answer. The Client Area reads only
// `app.capabilities` and the user's data to show more or less; `app.edition` is sent for display only.
//
// The capability maps are the ones of `src/shared/session/capabilities.fixtures.ts`, which mirror the backend's builders
// (`Capability::community()` and `CommunityCapabilities`, a demo Community panel without upgrade, Hub pairing and wizard; and
// `MultiUserCapabilities` of a panel with an Admin Area: Pro, Business, Multi). The rest of `/home` follows `HomePayload`:
// `user.hosting` (Usage only where the panel is one server), `user.api_access` (null in Community), `user.is_ss_default`, the services.
//
// Connect AI follows the rule "the Community panel's owner always; on a panel with an Admin Area, every client whose MCP the admin
// has on, in full (One-click connect and the command choice); with MCP off, none of it".

export type EditionKey = 'community' | 'pro' | 'business' | 'multi' | 'demo' | 'pro-no-mcp'

export interface EditionSpec {
  key: EditionKey
  /** `app.edition`: display only. */
  edition: string
  title: string
  /** A panel with an Admin Area (its clients see plans, limits, the API page). */
  paid: boolean
  multiServer: boolean
  demo: boolean
  /** The client's API access (`user.api_access`), as the admin's switches and the plan decide it. Null in Community. */
  apiAccess: { rest: boolean, mcp: boolean } | null
  /** The edition offers project templates (Business, Multi): `GET /projects/wordpress-templates` lists them. */
  templates: boolean
  /** The support link the administrator set (`app.support_link`); none by default. */
  supportLink?: string
}

/** The support link of `withSupportLink`. */
export const SUPPORT_LINK = 'https://support.example.test/'

/** The edition with a support link set: `app.support_link`, and on a paid panel the help capability that names it. */
export function withSupportLink (spec: EditionSpec): EditionSpec {
  return { ...spec, supportLink: SUPPORT_LINK }
}

export const EDITIONS: Record<EditionKey, EditionSpec> = {
  'community': { key: 'community', edition: 'single-server-community', title: 'Community', paid: false, multiServer: false, demo: false, apiAccess: null, templates: false },
  'pro': { key: 'pro', edition: 'single-server-pro', title: 'Single Server Pro', paid: true, multiServer: false, demo: false, apiAccess: { rest: true, mcp: true }, templates: false },
  'business': { key: 'business', edition: 'single-server-business', title: 'Single Server Business', paid: true, multiServer: false, demo: false, apiAccess: { rest: true, mcp: true }, templates: true },
  'multi': { key: 'multi', edition: 'multi-server-business', title: 'Multi Server Business', paid: true, multiServer: true, demo: false, apiAccess: { rest: true, mcp: true }, templates: true },
  'demo': { key: 'demo', edition: 'single-server-community', title: 'Community demo', paid: false, multiServer: false, demo: true, apiAccess: null, templates: false },
  'pro-no-mcp': { key: 'pro-no-mcp', edition: 'single-server-pro', title: 'Single Server Pro, MCP for clients off', paid: true, multiServer: false, demo: false, apiAccess: { rest: false, mcp: false }, templates: false },
}

/** The four editions, in the order of the matrix. */
export const MAIN_EDITIONS: EditionSpec[] = [EDITIONS.community, EDITIONS.pro, EDITIONS.business, EDITIONS.multi]
/** Every panel the matrix runs: the four editions, the demo panel and a paid client without MCP. */
export const ALL_EDITIONS: EditionSpec[] = [...MAIN_EDITIONS, EDITIONS.demo, EDITIONS['pro-no-mcp']]

/**
 * What the server sends a signed-in user of the edition: the merged fixtures of `src/shared/session/capabilities.fixtures.ts`
 * (`CommunityCapabilities` / `MultiUserCapabilities`), with the entries that follow this user's API access (`UserApiPolicy`): Connect AI
 * in full with MCP on and off without it, My Account's API tab with either API, its REST reference with REST. A paid panel's help item is the
 * provider's support where the administrator set a support link and none without one.
 */
export function editionCapabilities (spec: EditionSpec): HomeCapabilities {
  if (!spec.paid) {
    return spec.demo ? DEMO_CAPABILITIES : COMMUNITY_CAPABILITIES
  }
  const rest = spec.apiAccess?.rest === true
  const mcp = spec.apiAccess?.mcp === true
  return {
    ...(spec.multiServer ? MULTI_SERVER_CAPABILITIES : SINGLE_SERVER_CAPABILITIES),
    connect_ai: mcp ? { oauth: true, commands: true } : false,
    account_api: rest || mcp ? 'user' : false,
    api_reference: rest,
    help: spec.supportLink ? 'support' : false,
  }
}

/** The Engine's sites base the onboarding offers a free subdomain of. */
const SITES_BASE = 'panelalpha.online'

/** The onboarding fields of a service: Community's simple onboarding, or a plan's standard form (a paid plan with its own theme). */
function onboardingFields (paid: boolean): Record<string, unknown> {
  return {
    install_method: paid ? 'standard' : 'simple',
    onboarding_mode: paid ? 'advanced' : 'simple',
    ask_for_domain: true,
    ask_for_site_name: false,
    ask_for_wordpress_version: true,
    force_install: false,
    choose_theme: false,
    standard_fields: { language: false, database_name: false, database_prefix: false, admin_username: false, admin_email: false, admin_password: false },
    // A paid plan with a default theme skips the theme step and opens the standard form.
    plan_default_theme: paid ? 'twentytwentyfive' : null,
    quick_allow_to_choose_themes: false,
    is_installed_from_template: false,
    standard_force_template: false,
    onboarding: {
      installation_type: { wordpress: true, git: true, files: true, go: true, migrations: true },
      user_configurable_options: [],
      super_quick_post_installation_action: 'none',
      super_quick_ask_for_site_name: false,
      ask_for_site_name: false,
      super_quick_redirect_delay_after_site_creation: 0,
      server_allow_domain_transfer: false,
      domain_transfer_enabled: false,
      can_select_reseller_user: false,
      eager_domain_dns_verification_enabled: false,
      dns_settings: { domain_verification: 'none', valid_cname_addresses: [], verification_methods: ['resolve_a_record'], verification_mode: 'any', display_options: ['a_records'] },
      domains_blacklist: [],
      subdomain_bases: [SITES_BASE],
      account_config: { memory_limit: 2048 },
    },
  }
}

export interface ServiceFixture {
  id: number
  name: string
  /** The projects of the service (ids of `PROJECTS`). */
  projects: number[]
}

/** The services of a user: Community has its one synthetic service; a Multi client has a plan on each of two servers. */
export function editionServices (spec: EditionSpec): ServiceFixture[] {
  if (spec.multiServer) {
    return [
      { id: 1, name: 'Business Plan', projects: [41, 42] },
      { id: 2, name: 'Business Plan EU', projects: [] },
    ]
  }
  return [{ id: 1, name: spec.paid ? 'Business Plan' : 'Community', projects: [41, 42] }]
}

/** `user.services[]` of `/home` (`HomePayload::service()`). */
function homeService (spec: EditionSpec, service: ServiceFixture): Record<string, unknown> {
  return {
    id: service.id,
    plan_id: spec.paid ? 3 : null,
    plan_name: service.name,
    instance_limit: spec.paid ? 10 : 1000,
    instance_count: service.projects.length,
    hosting_accounts: service.projects.map(id => ({ id, service_id: service.id, domain: id === 41 ? 'studio.example.com' : 'shop.example.com', details: {}, status: 'active', host_c_names: [], ipv4_addresses: ['203.0.113.10'] })),
    ...onboardingFields(spec.paid),
    status: 'active',
    plan_upgrade_link: null,
    dns_server: null,
    hosting_server: { ip_v4_addresses: ['203.0.113.10'] },
    is_trial: false,
    trial_expiry_at: null,
    create_instance_from_backup_enabled: false,
  }
}

const LITE_HOME = JSON.parse(readFileSync(new URL('../../parity/fixtures/lite/home.json', import.meta.url), 'utf8')) as { app: Record<string, unknown> }

/** The signed-in `/home` of the edition. */
export function editionHome (spec: EditionSpec): Record<string, any> {
  const app = structuredClone(LITE_HOME.app)
  const services = editionServices(spec)
  return {
    app: {
      ...app,
      name: 'PanelAlpha',
      edition: spec.edition,
      community_panel: !spec.paid,
      single_server: { active: !spec.multiServer, server_id: null, has_running_tasks: false, has_uncompleted_imports: false },
      demo_mode: spec.demo,
      hub_paired: false,
      go_catalog: false,
      ai_console: false,
      billing_enabled: false,
      support_link: spec.supportLink ?? null,
      upload_max_bytes: 268_435_456,
      capabilities: editionCapabilities(spec),
    },
    user: {
      email: 'jane@example.com',
      first_name: 'Jane',
      last_name: 'Doe',
      name: 'Jane Doe',
      company_name: null,
      language: 'en',
      dark_mode: false,
      gravatar_hash: '9e26471d35a78862c17e467d87cddedf',
      two_factor_auth_enabled: false,
      new_device_detection: 'ip, device, browser',
      services: services.map(service => homeService(spec, service)),
      reseller_settings: null,
      // The single-server panel's default user: the Community panel's owner; the matrix's paid users are clients.
      is_ss_default: !spec.paid,
      order_service_link: null,
      service_unsuspend_link: null,
      order_domain_link: null,
      has_hosting_access: true,
      // `HomePayload::hosting()`: Usage only where the panel is one server; no DNS or e-mail servers in these services.
      hosting: { pages: spec.multiServer ? ['containers'] : ['usage', 'containers'], service_switcher: services.length > 1 },
      password_change_required: false,
      password_generated: false,
      two_factor_auth_required: false,
      api_access: spec.apiAccess,
    },
  }
}

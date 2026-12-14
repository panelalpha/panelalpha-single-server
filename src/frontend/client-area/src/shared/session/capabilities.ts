/**
 * What the Client Area offers on this panel, to this user: `app.capabilities` of `/home`. The Client Area is one interface in every
 * edition (the Community panel's pages, navigation and layout); the server decides each difference between panels and names it here,
 * and the interface shows more or less accordingly. Nothing in the SPA branches on the edition's name (`app.edition` is for display,
 * `@/shared/session/edition`); `scripts/arch-boundaries/no-edition-branching.test.ts` keeps it so.
 *
 * The server sends every key. Before `/home` is known, and for a backend that sends no map, every capability is off
 * ({@link NO_CAPABILITIES}), so nothing shows that the server did not offer.
 */
export interface HomeCapabilities {
  /** The first-run wizard's steps after the account (`/wizard/*`). */
  setup_wizard: boolean
  /** The panel's own Settings page: the tabs this user may open (`general`, `backups`, `ai-console`); empty: no page. */
  settings: readonly string[]
  /** The Tasks page and its user menu item. */
  tasks_page: boolean
  /** "Upgrade": the navbar button, the user menu item and the modal. */
  upgrade: boolean
  /** Pairing with PanelAlpha Hub from the Client Area: the menu's reminder, the locked GO! card and its "connect" prompt. */
  hub_pairing: boolean
  /** The Connect AI tab and page; `oauth`: One-click connect, `commands`: a token's commands come from the owner's API settings. */
  connect_ai: false | { oauth: boolean, commands: boolean }
  /**
   * My Account's API tab with the user's own REST and MCP keys: `owner`, the panel's owner, who also turns its REST API and MCP on
   * and off there; `user`, the keys of the user API, on as the administrator allows them; false, no tab.
   */
  account_api: false | 'owner' | 'user'
  /** The REST reference linked from My Account's API tab (`/my-account/api/docs`). */
  api_reference: boolean
  /** The user menu's dark mode switch. */
  dark_mode_switch: boolean
  /** The Admin Area dropdown and "Full server management" of the panel's own administrator. */
  admin_area: boolean
  /**
   * The panel is managed in its Admin Area: its own pages (the panel's users and admins, plans, servers, reports, logs, settings) are
   * pages of that app, so the Client Area has none of their addresses and a visit to one leads to My Projects
   * (`app/router/panel-page-guard.ts`). Off on the Community panel, whose owner's pages are this one's.
   */
  admin_managed: boolean
  /** `/sso-login`: an administrator signs in as a user. */
  sso_login: boolean
  /** The Reseller Area's pages exist; a user sees them with `user.reseller_settings`. */
  reseller_area: boolean
  /** The user menu's help item: PanelAlpha's community (Discord), the provider's support (with `support_link`), or none (false). */
  help: false | 'community' | 'support'
  /** The My Plans page and its menu item. */
  services_page: boolean
  /** My Plans shows each plan's project limits and the plan's usage; changing a limit follows the project's `general.manage_limits`. */
  service_limits: boolean
  /** "Open Project" on a project's card, its top bar and the installation dialog. */
  open_project: boolean
  /** A one-click login to a project's admin: the dialog that checks the domain and offers the preview, or the link at once. */
  admin_sso: 'dialog' | 'direct'
  /** The project preview: the Preview buttons and dialogs. */
  preview: boolean
  /** Dropping an archive or a folder on the project list deploys it. */
  drag_drop_deploy: boolean
  /** The server's own metrics: the Usage page's graphs and the share-of-server rings of a project. */
  server_metrics: boolean
  /** The hosting sections a project's Advanced tab may list; the project's privileges still decide each. */
  hosting_sections: readonly string[]
  /** A project's page follows its certificate order live. */
  ssl_live_updates: boolean
  /** The loading speed cards of a project's General tab. */
  loading_speed: boolean
  /** `plan_limits`: a plan limits backups (usage chips, a reached limit); `store_setup`: this user sets the backup store up in Settings. */
  backups: { plan_limits: boolean, store_setup: boolean }
}

export type CapabilityName = keyof HomeCapabilities

/** Every capability off: the answer while `/home` is unknown. */
export const NO_CAPABILITIES: HomeCapabilities = Object.freeze({
  setup_wizard: false,
  settings: [],
  tasks_page: false,
  upgrade: false,
  hub_pairing: false,
  connect_ai: false,
  account_api: false,
  api_reference: false,
  dark_mode_switch: false,
  admin_area: false,
  admin_managed: false,
  sso_login: false,
  reseller_area: false,
  help: false,
  services_page: false,
  service_limits: false,
  open_project: false,
  admin_sso: 'dialog',
  preview: false,
  drag_drop_deploy: false,
  server_metrics: false,
  hosting_sections: [],
  ssl_live_updates: false,
  loading_speed: false,
  backups: { plan_limits: false, store_setup: false },
})

/** What the readers take: `/home` (`HomeResponse`) or any object with its `app.capabilities`. */
export type CapabilitySource = { app?: { capabilities?: unknown } | null } | null | undefined

function isRecord (value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function stringList (value: unknown): readonly string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : []
}

/** The whole map of `/home`, each entry in its type; an absent or malformed entry is off. */
export function capabilities (home: CapabilitySource): HomeCapabilities {
  const sent = home?.app?.capabilities
  if (!isRecord(sent)) {
    return NO_CAPABILITIES
  }
  const on = (name: CapabilityName): boolean => sent[name] === true
  const connectAi = sent.connect_ai
  const backups = isRecord(sent.backups) ? sent.backups : {}
  return {
    setup_wizard: on('setup_wizard'),
    settings: stringList(sent.settings),
    tasks_page: on('tasks_page'),
    upgrade: on('upgrade'),
    hub_pairing: on('hub_pairing'),
    connect_ai: isRecord(connectAi) ? { oauth: connectAi.oauth === true, commands: connectAi.commands === true } : false,
    account_api: sent.account_api === 'owner' || sent.account_api === 'user' ? sent.account_api : false,
    api_reference: on('api_reference'),
    dark_mode_switch: on('dark_mode_switch'),
    admin_area: on('admin_area'),
    admin_managed: on('admin_managed'),
    sso_login: on('sso_login'),
    reseller_area: on('reseller_area'),
    help: sent.help === 'community' || sent.help === 'support' ? sent.help : false,
    services_page: on('services_page'),
    service_limits: on('service_limits'),
    open_project: on('open_project'),
    admin_sso: sent.admin_sso === 'direct' ? 'direct' : 'dialog',
    preview: on('preview'),
    drag_drop_deploy: on('drag_drop_deploy'),
    server_metrics: on('server_metrics'),
    hosting_sections: stringList(sent.hosting_sections),
    ssl_live_updates: on('ssl_live_updates'),
    loading_speed: on('loading_speed'),
    backups: { plan_limits: backups.plan_limits === true, store_setup: backups.store_setup === true },
  }
}

/** One capability of `/home`. */
export function capability<Name extends CapabilityName> (home: CapabilitySource, name: Name): HomeCapabilities[Name] {
  return capabilities(home)[name]
}

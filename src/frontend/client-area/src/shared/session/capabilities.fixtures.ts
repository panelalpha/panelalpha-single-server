import type { HomeCapabilities } from './capabilities'

// The maps the backend sends, for tests: the Community panel's (`Capability::community()`), and a client's on a panel with an
// Admin Area (`MultiUserCapabilities`), single-server and multi-server. A test changes single entries with `overrides`.

export const COMMUNITY_CAPABILITIES: HomeCapabilities = {
  setup_wizard: true,
  settings: ['general', 'backups', 'ai-console'],
  tasks_page: true,
  upgrade: true,
  hub_pairing: true,
  connect_ai: { oauth: true, commands: true },
  account_api: 'owner',
  api_reference: true,
  dark_mode_switch: true,
  admin_area: false,
  admin_managed: false,
  sso_login: false,
  reseller_area: false,
  help: 'community',
  services_page: false,
  service_limits: false,
  open_project: true,
  admin_sso: 'dialog',
  preview: true,
  drag_drop_deploy: true,
  server_metrics: true,
  hosting_sections: ['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers'],
  ssl_live_updates: true,
  loading_speed: true,
  backups: { plan_limits: false, store_setup: true },
}

/** A demo Community panel: no upgrade, no Hub pairing, no setup wizard. */
export const DEMO_CAPABILITIES: HomeCapabilities = { ...COMMUNITY_CAPABILITIES, setup_wizard: false, upgrade: false, hub_pairing: false }

/**
 * A client of a single-server panel with an Admin Area (Pro, Single Server Business): MCP on, REST off, not the default user.
 * MCP on means all of Connect AI, One-click connect and the command choice, for every client; with MCP off `connect_ai` is false.
 * No support link set: no help item (`help: 'support'` comes with `app.support_link`).
 */
export const SINGLE_SERVER_CAPABILITIES: HomeCapabilities = {
  ...COMMUNITY_CAPABILITIES,
  setup_wizard: false,
  settings: [],
  tasks_page: true,
  upgrade: false,
  hub_pairing: false,
  connect_ai: { oauth: true, commands: true },
  account_api: 'user',
  api_reference: false,
  // The panel is managed in its Admin Area: its own pages are not the Client Area's.
  admin_managed: true,
  sso_login: true,
  reseller_area: true,
  help: false,
  services_page: true,
  service_limits: true,
  backups: { plan_limits: true, store_setup: false },
}

/** A client of a multi-server panel: no server metrics. */
export const MULTI_SERVER_CAPABILITIES: HomeCapabilities = {
  ...SINGLE_SERVER_CAPABILITIES,
  server_metrics: false,
}

const BY_EDITION: Record<string, HomeCapabilities> = {
  'single-server-community': COMMUNITY_CAPABILITIES,
  'single-server-pro': SINGLE_SERVER_CAPABILITIES,
  'single-server-business': SINGLE_SERVER_CAPABILITIES,
  'single': SINGLE_SERVER_CAPABILITIES,
  'multi-server-business': MULTI_SERVER_CAPABILITIES,
  'multi': MULTI_SERVER_CAPABILITIES,
}

/**
 * The `app` keys of `/home` a panel of that edition sends: its name (display only) and the capabilities the backend decides for
 * it. The code under test reads the capabilities; the name is here only because the backend sends both.
 */
export function editionApp (edition: string, overrides: Partial<HomeCapabilities> = {}): { edition: string, capabilities: HomeCapabilities } {
  const capabilities = BY_EDITION[edition]
  if (!capabilities) {
    throw new Error(`No capability fixture for the edition "${edition}"`)
  }
  return { edition, capabilities: { ...capabilities, ...overrides } }
}

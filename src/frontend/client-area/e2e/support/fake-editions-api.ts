import type { Handler, HandlerSpec } from '../../parity/states/state'
import type { EditionSpec } from './editions'
import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { pickFromSequence } from '../../parity/lib/sequence'
import { CONTAINERS_PROJECT_PRIVILEGES, containersProjectHandlers } from '../../parity/states/containers'
import { cronProjectHandlers } from '../../parity/states/cron'
import { databasesProjectHandlers } from '../../parity/states/databases'
import { domainsProjectHandlers } from '../../parity/states/domains'
import { ftpProjectHandlers } from '../../parity/states/ftp'
import { fileManagerHandlers, hostingService, metricsCurrentBody, metricsPeriodBody } from '../../parity/states/hosting'
import { INSTANCE_PAGE_DNS } from '../../parity/states/instance'
import { ADVANCED_PRIVILEGES, advancedFrameHandlers, advancedInstance } from '../../parity/states/instance-advanced-frame'
import { backupRow, backupsSchedule, backupsUsage } from '../../parity/states/instance-backups.parity'
import { chooseTemplateHandlers, templateThemes } from '../../parity/states/onboarding'
import { sftpProjectHandlers } from '../../parity/states/sftp'
import { editionCapabilities, editionHome, editionServices } from './editions'

// Fake of the API for the edition matrix (`e2e/editions/*.spec.ts`): every screen the matrix opens, answered the same way on every
// edition except where the backend itself answers differently per edition (`/home`, the services, the templates list). The project
// screens come from the parity handlers of the Advanced tab (project 41, a WordPress site); project 42 is a Docker project (`custom`,
// a container) with the same sections. A request nobody answers is listed in `unhandled`, and the fixture fails the test with it.

const FIXTURES = new URL('../../parity/fixtures/lite/', import.meta.url)

/** The WordPress project and the Docker project of the matrix. */
export const WORDPRESS_PROJECT = 41
export const DOCKER_PROJECT = 42

export interface FakeEditionsBackend {
  /** Requests no handler answers. The fixture fails the test with these. */
  readonly unhandled: string[]
  /** The edition the fake answers as; set before the first navigation (`use`). */
  edition: EditionSpec | null
  /** Extra handlers of a test, over the defaults. */
  extra: Record<string, Handler>
  /** The backup store of the projects (default: set up). */
  backups: BackupsOptions
  /**
   * Changes the `/home` the fake answers, after the edition's own is built and before it is sent (and handed to handler functions).
   * It may mutate the object or return a new one (the returned one is used). Default: unset, the edition's `/home` as is.
   */
  homePatch?: (home: Record<string, any>) => Record<string, any> | void
}

function readFixture (name: string): any {
  return JSON.parse(readFileSync(new URL(name, FIXTURES), 'utf8'))
}

/** The handlers of project 41 moved to project 42 (`/projects/41` in a key or a body path). */
function forProject (handlers: Record<string, Handler>, id: number): Record<string, Handler> {
  return Object.fromEntries(Object.entries(handlers).map(([key, handler]) => [key.replaceAll(`/projects/${WORDPRESS_PROJECT}`, `/projects/${id}`), handler]))
}

/**
 * The privileges a project of the edition has. The real Community backend never sends `general.manage_shared_access` (its Share is a
 * Pro teaser); the fake follows it where the edition's capabilities have `upgrade` on. (Not `!edition.paid`: a demo has no `upgrade`.)
 */
function privilegesFor (edition: EditionSpec, privileges: string[]): string[] {
  return editionCapabilities(edition).upgrade ? privileges.filter(privilege => privilege !== 'general.manage_shared_access') : privileges
}

/** The WordPress project: every hosting privilege, so the Advanced tab may list every section the panel offers. */
function wordpressProject (edition: EditionSpec): Record<string, unknown> {
  return advancedInstance(privilegesFor(edition, ADVANCED_PRIVILEGES), { name: 'Studio Blog', service_id: 1 })
}

/** The Docker project: a `custom` project run as containers, with the same hosting privileges and the containers one. */
function dockerProject (edition: EditionSpec): Record<string, unknown> {
  // No WordPress screens: the plugin list and the installation details are WordPress-only.
  const privileges = CONTAINERS_PROJECT_PRIVILEGES.filter(privilege => !['wordpress.manage_plugins', 'wordpress.view_installation_details'].includes(privilege))
  return advancedInstance(privilegesFor(edition, privileges), {
    id: DOCKER_PROJECT,
    name: 'Shop API',
    url: 'https://shop.example.com',
    domain: 'shop.example.com',
    type: 'custom',
    app_type: 'custom',
    is_container: true,
    version: null,
    service_id: 1,
  })
}

export interface BackupsOptions {
  /** The project's backups go to a store (`store_configured`); without one, nothing can be backed up. */
  store: boolean
}

/** The Backups tab of a project: two backups, the plan's usage (sent in every edition; only a plan-limited one shows it) and the schedule. */
function backupsEndpoints (id: number, options: BackupsOptions): Record<string, Handler> {
  const rows = [backupRow(1, { name: 'Manual backup', size: 1_610_612_736 }), backupRow(2, { type: 'automatic', size: 1_288_490_189 })]
  const schedule = options.store ? backupsSchedule : { ...backupsSchedule, frequency: 'never', store_configured: false }
  return {
    [`GET /projects/${id}/wordpress/backups`]: { json: { data: rows, meta: { usage: backupsUsage } } },
    [`GET /projects/${id}/wordpress/automatic-backup`]: { json: { data: schedule } },
  }
}

/** The reports of a project's General tab: empty, as a new project has them. */
function reportingEndpoints (id: number): Record<string, Handler> {
  return {
    [`GET /projects/${id}/reporting/visitors/last-week`]: {
      json: { data: { visits: { records: [], total: 0, previous_total: 0 }, visits_length: { records: [], total: 0, previous_total: 0 } } },
    },
    [`GET /projects/${id}/reporting/bandwidth/last-week`]: { json: { data: { records: [], total: 0 } } },
  }
}

/** `GET /community/api-access`: the user's API access with both APIs on and a small catalogue. */
const API_ACCESS = {
  mcp: { enabled: true, active_tokens: 0 },
  rest: { catalog_available: true, enabled: true, active_tokens: 0 },
  catalog: {
    mcp: [{ name: 'project_list', toolset: 'projects', access: 'read', deletes: false, project_scoped: true }],
    rest: [{ key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, project_scoped: true }],
  },
  rest_base_url: 'https://panel.example.test/api',
}

const USER_API_REST = [{ key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, summary: 'List projects', panel: true }]
const USER_API_MCP = [{ name: 'project_list', toolset: 'projects', method: null, access: 'read', deletes: false, summary: 'List projects', panel: true }]

const COMMUNITY_SETTINGS = {
  name: 'Acme Panel',
  url: 'https://panel.example.test',
  default_language: 'en',
  default_date_format: 'YYYY-MM-DD',
  languages: ['en'],
  date_formats: ['YYYY-MM-DD', 'DD/MM/YYYY', 'MM/DD/YYYY'],
}

const TASKS = {
  data: [
    { id: 1, action: 'deploy', job_type: null, status: 'completed', error: null, username: 'jane', project: { id: 42, name: 'Shop API' }, queued_at: '2026-11-30T10:00:00Z', started_at: '2026-11-30T10:00:05Z', finished_at: '2026-11-30T10:01:00Z' },
  ],
  meta: { total: 1, last_page: 1 },
}

function projectsList (edition: EditionSpec): Record<string, unknown> {
  const items = [wordpressProject(edition), dockerProject(edition)]
  return { data: items, meta: { total: items.length, current_page: 1, last_page: 1, per_page: 24 } }
}

/** Every handler of the matrix's screens for the edition. */
function handlersFor (edition: EditionSpec, backups: BackupsOptions): Record<string, Handler> {
  const wordpress = { json: { data: wordpressProject(edition) } }
  const docker = { json: { data: dockerProject(edition) } }
  const projectSections: Record<string, Handler> = {
    ...advancedFrameHandlers(),
    ...ftpProjectHandlers(),
    ...sftpProjectHandlers(),
    ...cronProjectHandlers(),
    ...databasesProjectHandlers(),
    ...domainsProjectHandlers(),
    ...containersProjectHandlers(),
    ...fileManagerHandlers([1]),
  }
  return {
    ...projectSections,
    ...forProject(projectSections, DOCKER_PROJECT),
    'GET /projects': { json: projectsList(edition) },
    [`GET /projects/${WORDPRESS_PROJECT}`]: wordpress,
    [`GET /projects/${DOCKER_PROJECT}`]: docker,
    'GET /notifications': { json: { data: [], meta: { total: 0 } } },
    'PUT /notifications/mark-as-read': { status: 204, body: '' },
    'GET /labels': { json: { data: [] } },
    'POST /broadcasting/auth': { status: 403, json: { message: 'The fake has no websocket.' } },
    // The templates a new site can be made from: only the edition that has templates lists them (`ProjectTemplate::offered()`).
    'GET /projects/wordpress-templates': { json: edition.templates
      ? { data: [{ id: 1, name: 'Agency starter', version: '6.8.1', woocommerce: null, enabled: true, created_at: '2026-11-01T10:00:00+00:00' }], meta: { total: 1 } }
      : { data: [], meta: { total: 0 } } },
    // The user's services: the hosting service the project sections read and the plan row of My Plans.
    'GET /services': { json: { data: editionServices(edition).map(service => hostingService({
      id: service.id,
      plan_name: service.name,
      domain: service.id === 1 ? 'studio.example.com' : 'eu.example.com',
      instances: service.projects.map(id => ({ id, domain: id === WORDPRESS_PROJECT ? 'studio.example.com' : 'shop.example.com', domain_type: 'main' })),
      instances_count: service.projects.length,
      plan_upgrade_link: null,
    })) } },
    ...reportingEndpoints(WORDPRESS_PROJECT),
    ...reportingEndpoints(DOCKER_PROJECT),
    ...backupsEndpoints(WORDPRESS_PROJECT, backups),
    ...backupsEndpoints(DOCKER_PROJECT, backups),
    // The onboarding: the plan's themes, the options of a service, the WordPress versions, the projects to clone, the domains.
    ...chooseTemplateHandlers(templateThemes),
    'GET /services/1/instance-options': { json: { data: { user_configurable_options: {} } } },
    'GET /services/2/instance-options': { json: { data: { user_configurable_options: {} } } },
    'GET /services/1/domains': { json: { data: [] } },
    'GET /services/2/domains': { json: { data: [] } },
    'GET /projects/wordpress-versions': { json: { data: ['6.8.1', '6.7.2'] } },
    // My Server: the server's graphs.
    'GET /server/metrics/current': { json: metricsCurrentBody() },
    'GET /server/metrics/last-5-minutes': { json: metricsPeriodBody('last-5-minutes') },
    'GET /community/tasks': { json: TASKS },
    // Connect AI and My Account's API tab: the Community owner's (Connect AI's MCP tokens and their log) and a paid client's (the user API).
    'GET /community/api-access': { json: API_ACCESS },
    'GET /connect-ai/api-access': { json: API_ACCESS },
    'GET /mcp-tokens': { json: { data: [] } },
    'GET /mcp-activity-logs': { json: { current_page: 1, data: [], last_page: 1, per_page: 20, total: 0 } },
    'GET /mcp-tokens/activity': { json: { data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } } },
    'GET /user-api/catalogue': ({ query }) => ({ json: { data: query.get('kind') === 'mcp' ? USER_API_MCP : USER_API_REST } }),
    'GET /user-api/tokens': { json: { data: [] } },
    'GET /user-api/activity': { json: { current_page: 1, data: [], last_page: 1, per_page: 20, total: 0 } },
    'GET /user-api/status': { json: { data: { rest: { enabled: edition.apiAccess?.rest === true }, mcp: { enabled: edition.apiAccess?.mcp === true } } } },
    // The Community panel's Settings (as `parity/states/settings-general.parity.ts` answers them; that file registers parity tests on import).
    'GET /community/settings': { json: COMMUNITY_SETTINGS },
    'GET /community/hub': { json: { paired: false } },
    'POST /community/upgrade/start': { status: 502, json: { message: 'PanelAlpha could not be reached. Try again.' } },
    'GET /community/backups': {
      json: {
        store: null,
        defaults: { auto_enable: false, frequency: 'daily', hour: 2, day_of_week: null, day_of_month: null, keep_last: 7 },
        drivers: ['local'],
        default_local_location: '/var/backups',
      },
    },
    'GET /community/settings/sites-base-domain': { json: { domain: 'panelalpha.online' } },
  }
}

export async function installFakeEditionsBackend (page: Page): Promise<FakeEditionsBackend> {
  const translation = readFixture('translation.en.json')
  const unhandled: string[] = []
  const calls = new Map<string, number>()
  const backend: FakeEditionsBackend = { unhandled, edition: null, extra: {}, backups: { store: true } }

  const json = (route: Route, status: number, body: unknown) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })

  await page.route('**/api/**', async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname.replace(/^.*?\/api(?=\/)/, '')
    const key = `${request.method()} ${path}`
    const edition = backend.edition
    if (edition === null) {
      unhandled.push(`${key} (no edition set)`)
      await route.abort('failed')
      return
    }
    let home = editionHome(edition)
    home = backend.homePatch?.(home) ?? home

    if (key === 'GET /home') {
      await json(route, 200, home)
      return
    }
    if (request.method() === 'GET' && /^\/[A-Za-z_-]+\/translation\.json$/.test(path)) {
      await json(route, 200, translation)
      return
    }
    if (key === 'GET /csrf-cookie') {
      await route.fulfill({ status: 204, body: '' })
      return
    }

    const handlers = { ...handlersFor(edition, backend.backups), ...backend.extra }
    const handler = handlers[key]
    if (handler === undefined) {
      unhandled.push(key)
      await route.abort('failed')
      return
    }
    const index = calls.get(key) ?? 0
    calls.set(key, index + 1)
    const picked: HandlerSpec = pickFromSequence(handler, index)
    if (picked === 'hold') {
      return
    }
    const spec = typeof picked === 'function' ? picked({ home, query: url.searchParams }) : picked
    await route.fulfill({
      status: spec.status ?? 200,
      headers: spec.headers,
      ...(spec.json === undefined ? { body: spec.body ?? '' } : { contentType: 'application/json', body: JSON.stringify(spec.json) }),
    })
  })

  // The domain and certificate checks of the project page ask public resolvers from the browser: the project's A record matches.
  await page.route(/^https:\/\/(?:dns\.google|rdap\.org)\//, async route => {
    const google = new URL(route.request().url()).hostname === 'dns.google'
    await route.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify(google ? (INSTANCE_PAGE_DNS as { json: unknown }).json : {}) })
  })
  // The avatar of the user menu comes from Gravatar: blocked, so the run does not depend on the network.
  await page.route('**/www.gravatar.com/**', route => route.abort())

  return backend
}

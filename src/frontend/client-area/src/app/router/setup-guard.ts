import type { HomeResponse } from '@/shared/session/session.api'
import { capabilities, type HomeCapabilities } from '@/shared/session/capabilities'
import { WIZARD_PATH } from '@/shared/session/wizard-path'

/** Steps a guest may open while the first-run setup is required: Hub first (step 1), then the account or the server name (step 2). */
const WIZARD_GUEST_PATHS: ReadonlySet<string> = new Set(['/wizard/panelalpha-connect', '/wizard/general-config'])

/** The three step addresses, `/wizard` (the start page) aside: once the setup is done only the flow that is finishing it may open them. */
const WIZARD_STEP_PATHS: ReadonlySet<string> = new Set([...WIZARD_GUEST_PATHS, '/wizard/summary'])

/** `/wizard/` is the same page as `/wizard` for the router (non-strict), so a trailing slash must not slip past the comparisons. */
function routePath (path: string): string {
  return path.length > 1 ? path.replace(/\/+$/, '') : path
}

/** Whether the visit is the wizard itself, i.e. the screens the guard remembers the flow of. */
export function isWizardSetupPath (path: string): boolean {
  const normalized = routePath(path)
  return normalized === WIZARD_PATH || WIZARD_STEP_PATHS.has(normalized)
}

/**
 * First-run setup gate.
 * While the first-run setup is required every route leads to `/wizard`, except `/wizard` itself and its two guest steps. Once it is not,
 * `/wizard` leads away (to `/` when signed in, else to `/login`), and so do the three steps: only the browser that is finishing the setup
 * may open them (`wizardFlow`, the sessionStorage mark `shared/session/wizard-path.ts` writes and the finish clears), because the account
 * step and the Hub round trip load a new page once the account exists. Every other visit goes to `/` (signed in) or `/login`.
 * A page that needs a capability (`meta.capability`: tasks, settings, My Plans, the wizard steps after the account, Connect AI) leads to / on
 * a panel whose /home does not offer it (`OFFERED_PAGE`); for a guest on a page that needs a sign-in, only after the sign-in.
 * A guest of a paid panel that has no user yet (`app.setup_url`, e.g. `/admin/`) goes to that setup, another SPA (`{ href }`).
 * Returns a redirect target, or `undefined` to let the navigation pass.
 */
/** What each `meta.capability` asks of the map `/home` sends. */
export type OfferedPage = 'setup_wizard' | 'settings' | 'tasks_page' | 'services_page' | 'connect_ai' | 'connect_ai_oauth' | 'upgrade'

const OFFERED_PAGE: Record<OfferedPage, (offered: HomeCapabilities) => boolean> = {
  setup_wizard: offered => offered.setup_wizard,
  settings: offered => offered.settings.length > 0,
  tasks_page: offered => offered.tasks_page,
  services_page: offered => offered.services_page,
  connect_ai: offered => offered.connect_ai !== false,
  // The consent page of an MCP client's OAuth request: only where the panel offers One-click connect.
  connect_ai_oauth: offered => offered.connect_ai !== false && offered.connect_ai.oauth,
  // `/upgrade`: the Community panel's upgrade modal.
  upgrade: offered => offered.upgrade,
}

function isOfferedPage (value: unknown): value is OfferedPage {
  return typeof value === 'string' && value in OFFERED_PAGE
}

export interface SetupGuardRouteLike {
  path: string
  matched: ReadonlyArray<{ meta: Record<string, unknown> }>
}

/**
 * `app.setup_url` when it is an address the browser may load: a same-origin path (`/admin/`) or an http(s) URL. A protocol-relative
 * `//host` and any other scheme are refused.
 */
export function setupUrl (app: { setup_url?: unknown } | null | undefined): string | null {
  const url = app?.setup_url
  if (typeof url !== 'string' || url === '') {
    return null
  }
  if (url.startsWith('/') && !url.startsWith('//')) {
    return url
  }
  return /^https?:\/\//i.test(url) ? url : null
}

/** A redirect of the setup guard: a route of this SPA, or a full page load of another one (`href`, the Admin Area's setup). */
export type SetupGuardRedirect = { path: '/wizard' | '/' | '/login' } | { href: string }

export function resolveSetupGuardRedirect (
  to: SetupGuardRouteLike,
  home: Pick<HomeResponse, 'app'> | null | undefined,
  hasUser: boolean,
  wizardFlow = false,
): SetupGuardRedirect | undefined {
  const app = home?.app
  const required = Boolean(app?.setup_required)
  const path = routePath(to.path)

  if (required) {
    return path === WIZARD_PATH || WIZARD_GUEST_PATHS.has(path) ? undefined : { path: WIZARD_PATH }
  }
  // A paid panel without a user yet: its setup is the Admin Area wizard, so a guest goes there instead of a login no account can pass.
  const setupHref = hasUser ? null : setupUrl(app)
  if (setupHref) {
    return { href: setupHref }
  }
  if (path === WIZARD_PATH) {
    return { path: hasUser ? '/' : '/login' }
  }
  // A guest's /home carries no signed-in capabilities (no `connect_ai`), so a page that needs both a sign-in and a capability is left to the
  // auth gate: it keeps the address in `?redirect=` and the check runs again with the signed-in /home (the One-click connect consent's
  // `?resume=` survived only this way).
  const signInFirst = !hasUser && to.matched.some(record => record.meta.requiresAuth === true)
  if (app && !signInFirst) {
    const offered = capabilities(home)
    const needed = to.matched.map(record => record.meta.capability).filter(isOfferedPage)
    if (needed.some(page => !OFFERED_PAGE[page](offered))) {
      return { path: '/' }
    }
  }
  if (WIZARD_STEP_PATHS.has(path)) {
    return wizardFlow && hasUser ? undefined : { path: hasUser ? '/' : '/login' }
  }
  return undefined
}

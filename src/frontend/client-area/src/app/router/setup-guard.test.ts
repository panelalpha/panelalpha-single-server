import type { SetupGuardRouteLike } from './setup-guard'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { isWizardSetupPath, resolveSetupGuardRedirect, setupUrl } from './setup-guard'

type HomeArg = Parameters<typeof resolveSetupGuardRedirect>[1]

function route (path: string, meta: Record<string, unknown> = {}): SetupGuardRouteLike {
  return {
    path,
    matched: [{ meta }],
  }
}

function homeWith (setupRequired: boolean, ownPanel = true): HomeArg {
  return ({
    app: { setup_required: setupRequired, ...editionApp(ownPanel ? 'single-server-community' : 'single-server-pro'), community_panel: ownPanel },
  }) as HomeArg
}

const STEP_PATHS = ['/wizard/general-config', '/wizard/panelalpha-connect', '/wizard/summary']
const SUMMARY_META = { requiresAuth: true, capability: 'setup_wizard' }

describe('resolveSetupGuardRedirect', () => {
  it('sends any other route to /wizard while setup is required', () => {
    expect(resolveSetupGuardRedirect(route('/'), homeWith(true), false)).toEqual({ path: '/wizard' })
    expect(resolveSetupGuardRedirect(route('/login'), homeWith(true), false)).toEqual({ path: '/wizard' })
    expect(resolveSetupGuardRedirect(route('/projects/1'), homeWith(true), true)).toEqual({ path: '/wizard' })
    expect(resolveSetupGuardRedirect(route('/wizard/summary'), homeWith(true), false)).toEqual({ path: '/wizard' })
    expect(resolveSetupGuardRedirect(route('/wizard/summary'), homeWith(true), true)).toEqual({ path: '/wizard' })
  })

  it('lets /wizard and both guest steps through while setup is required', () => {
    expect(resolveSetupGuardRedirect(route('/wizard'), homeWith(true), false)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/wizard/panelalpha-connect'), homeWith(true), false)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/wizard/general-config'), homeWith(true), false)).toBeUndefined()
  })

  it('sends Connect AI to /wizard while setup is required and leaves it to requiresAuth once it is done', () => {
    expect(resolveSetupGuardRedirect(route('/wizard/connect-ai'), homeWith(true), false)).toEqual({ path: '/wizard' })
    expect(resolveSetupGuardRedirect(route('/wizard/connect-ai'), homeWith(true), true)).toEqual({ path: '/wizard' })
    // A guest after the setup is sent to /login by the auth guard (`requiresAuth`), not by this one.
    expect(resolveSetupGuardRedirect(route('/wizard/connect-ai', { requiresAuth: true, capability: 'setup_wizard' }), homeWith(false), false)).toBeUndefined()
  })

  it('sends /wizard to / when logged in and setup is done', () => {
    expect(resolveSetupGuardRedirect(route('/wizard'), homeWith(false), true)).toEqual({ path: '/' })
  })

  it('sends /wizard to /login when logged out and setup is done', () => {
    expect(resolveSetupGuardRedirect(route('/wizard'), homeWith(false), false)).toEqual({ path: '/login' })
  })

  it('closes every step to a signed-in user whose browser is not finishing the setup', () => {
    // Signed in as the panel's account, /wizard/* must not render the first-run wizard (steps, the summary with the admin e-mail).
    for (const path of STEP_PATHS) {
      expect(resolveSetupGuardRedirect(route(path, SUMMARY_META), homeWith(false), true)).toEqual({ path: '/' })
      expect(resolveSetupGuardRedirect(route(path, SUMMARY_META), homeWith(false, false), true)).toEqual({ path: '/' })
    }
  })

  it('closes every step to a guest once the setup is done', () => {
    for (const path of STEP_PATHS) {
      expect(resolveSetupGuardRedirect(route(path), homeWith(false), false)).toEqual({ path: '/login' })
    }
  })

  it('keeps the steps of the flow that is finishing the setup open to its signed-in user', () => {
    // The account step and the Hub round trip load a new page once the account exists; the remaining steps must stay reachable there.
    for (const path of STEP_PATHS) {
      expect(resolveSetupGuardRedirect(route(path, SUMMARY_META), homeWith(false), true, true)).toBeUndefined()
    }
    // The start page leads away even inside the flow: the flow is in its steps.
    expect(resolveSetupGuardRedirect(route('/wizard'), homeWith(false), true, true)).toEqual({ path: '/' })
    // A guest is not signed in, so no flow of theirs is finishing.
    expect(resolveSetupGuardRedirect(route('/wizard/general-config'), homeWith(false), false, true)).toEqual({ path: '/login' })
  })

  it('reads a trailing slash like the path without it', () => {
    expect(resolveSetupGuardRedirect(route('/wizard/'), homeWith(true), false)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/wizard/general-config/'), homeWith(true), false)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/wizard/'), homeWith(false), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(route('/wizard/general-config/'), homeWith(false), false)).toEqual({ path: '/login' })
    expect(resolveSetupGuardRedirect(route('/wizard/panelalpha-connect/'), homeWith(true), false)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/wizard/general-config/'), homeWith(false), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(route('/wizard/summary/'), homeWith(false), true, true)).toBeUndefined()
  })

  it('sends the read-only first step to / on a panel whose /home offers no setup wizard (setup_wizard)', () => {
    const first = route('/wizard/general-config', { capability: 'setup_wizard' })
    expect(resolveSetupGuardRedirect(first, homeWith(false), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(first, homeWith(false, false), true)).toEqual({ path: '/' })
    // While the setup is required the first step is open whatever /home says about the panel.
    expect(resolveSetupGuardRedirect(first, homeWith(true, false), false)).toBeUndefined()
    // Without setup_wizard (a panel set up in its Admin Area) the flow of a setup keeps nothing open there.
    expect(resolveSetupGuardRedirect(first, homeWith(false, false), true, true)).toEqual({ path: '/' })
  })

  it('leaves other routes alone when setup is done', () => {
    expect(resolveSetupGuardRedirect(route('/projects'), homeWith(false), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/login'), homeWith(false), false)).toBeUndefined()
  })

  it('sends a page that needs a capability to / where /home does not offer it', () => {
    const tasks = route('/tasks', { capability: 'tasks_page' })
    const noTasks = { app: { ...editionApp('single-server-pro', { tasks_page: false }) } } as HomeArg
    expect(resolveSetupGuardRedirect(tasks, noTasks, true)).toEqual({ path: '/' })
    // A client of a panel with an Admin Area has the Tasks page too (their own and shared projects' tasks).
    expect(resolveSetupGuardRedirect(tasks, homeWith(false, false), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(tasks, homeWith(false, true), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/projects'), homeWith(false, false), true)).toBeUndefined()
    const settings = route('/settings', { capability: 'settings' })
    expect(resolveSetupGuardRedirect(settings, homeWith(false, false), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(settings, homeWith(false, true), true)).toBeUndefined()
  })

  it('opens My Plans only where /home offers it (`services_page`): a client of a panel with plans, a Community panel with billing', () => {
    const plans = route('/services', { capability: 'services_page' })
    const app = (edition: string, overrides: Record<string, unknown> = {}) => ({ app: { setup_required: false, ...editionApp(edition, overrides) } }) as HomeArg
    expect(resolveSetupGuardRedirect(plans, app('single-server-community'), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(plans, app('single-server-community', { services_page: true }), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(plans, app('single-server-pro'), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(plans, app('multi-server-business'), true)).toBeUndefined()
  })

  it('opens Connect AI where /home offers it, and its OAuth consent only with One-click connect', () => {
    const page = route('/connect-ai', { capability: 'connect_ai' })
    const consent = route('/connect-ai/authorize', { capability: 'connect_ai_oauth' })
    const app = (overrides: Record<string, unknown>) => ({ app: { setup_required: false, ...editionApp('multi-server-business', overrides) } }) as HomeArg
    expect(resolveSetupGuardRedirect(page, app({ connect_ai: { oauth: false, commands: false } }), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(consent, app({ connect_ai: { oauth: false, commands: false } }), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(page, app({ connect_ai: false }), true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(consent, homeWith(false, true), true)).toBeUndefined()
  })

  it('leaves a guest on a page that needs a sign-in and a capability to the auth gate, so the address survives the login', () => {
    // A guest /home of a panel with One-click connect: no `connect_ai` before the sign-in.
    const guestHome = { app: { setup_required: false, ...editionApp('single-server-business', { connect_ai: false }) } } as HomeArg
    const consent: SetupGuardRouteLike = {
      path: '/connect-ai/authorize',
      matched: [{ meta: { requiresAuth: true, capability: 'connect_ai_oauth' } }],
    }
    expect(resolveSetupGuardRedirect(consent, guestHome, false)).toBeUndefined()
    // Signed in, the capability decides as before.
    expect(resolveSetupGuardRedirect(consent, guestHome, true)).toEqual({ path: '/' })
    // A guest page that needs no sign-in is still checked.
    expect(resolveSetupGuardRedirect(route('/tasks', { capability: 'tasks_page' }), { app: { ...editionApp('single-server-pro', { tasks_page: false }) } } as HomeArg, false))
      .toEqual({ path: '/' })
  })

  it('opens /upgrade only where /home offers the upgrade (Community), else leads to /', () => {
    const upgrade = route('/upgrade', { requiresAuth: true, capability: 'upgrade' })
    expect(resolveSetupGuardRedirect(upgrade, homeWith(false, true), true)).toBeUndefined()
    expect(resolveSetupGuardRedirect(upgrade, homeWith(false, false), true)).toEqual({ path: '/' })
  })

  it('sends a guest of a paid panel without a user yet to app.setup_url (the Admin Area wizard) instead of /login', () => {
    const paid = (setup_url: unknown) => ({ app: { setup_required: false, ...editionApp('single-server-business'), setup_url } }) as HomeArg
    expect(resolveSetupGuardRedirect(route('/login'), paid('/admin/'), false)).toEqual({ href: '/admin/' })
    expect(resolveSetupGuardRedirect(route('/projects', { requiresAuth: true }), paid('/admin/'), false)).toEqual({ href: '/admin/' })
    expect(resolveSetupGuardRedirect(route('/wizard'), paid('/admin/'), false)).toEqual({ href: '/admin/' })
    expect(resolveSetupGuardRedirect(route('/login'), paid('https://panel.example.com:8443/admin/'), false))
      .toEqual({ href: 'https://panel.example.com:8443/admin/' })
    // null (a panel with users), and Community, keep the login and /wizard
    expect(resolveSetupGuardRedirect(route('/login'), paid(null), false)).toBeUndefined()
    expect(resolveSetupGuardRedirect(route('/wizard'), paid(null), false)).toEqual({ path: '/login' })
    expect(resolveSetupGuardRedirect(route('/projects'), homeWith(true), false)).toEqual({ path: '/wizard' })
    // a signed-in user is never sent away
    expect(resolveSetupGuardRedirect(route('/projects'), paid('/admin/'), true)).toBeUndefined()
  })

  it('takes only a same-origin path or an http(s) URL as setup_url', () => {
    expect(setupUrl({ setup_url: '/admin/' })).toBe('/admin/')
    expect(setupUrl({ setup_url: 'https://a.example.com/admin/' })).toBe('https://a.example.com/admin/')
    expect(setupUrl({ setup_url: '//evil.example.com/' })).toBeNull()
    expect(setupUrl({ setup_url: 'javascript:alert(1)' })).toBeNull()
    expect(setupUrl({ setup_url: '' })).toBeNull()
    expect(setupUrl({ setup_url: null })).toBeNull()
    expect(setupUrl({})).toBeNull()
    expect(setupUrl(null)).toBeNull()
  })

  it('leaves a page that needs a capability alone before /home is loaded', () => {
    expect(resolveSetupGuardRedirect(route('/tasks', { capability: 'tasks_page' }), {} as HomeArg, true)).toBeUndefined()
  })

  it('treats a failed GET /home (null) as setup done: the wizard leads to /login, a page that needs a capability passes', () => {
    expect(resolveSetupGuardRedirect(route('/wizard'), null, false)).toEqual({ path: '/login' })
    expect(resolveSetupGuardRedirect(route('/wizard/summary', SUMMARY_META), null, false)).toEqual({ path: '/login' })
    expect(resolveSetupGuardRedirect(route('/tasks', { capability: 'tasks_page' }), null, true)).toBeUndefined()
  })

  it('lets /wizard through when it is matched by the catch-all while setup is required (no loop)', () => {
    const catchAll: SetupGuardRouteLike = { path: '/wizard', matched: [{ meta: { catchAll: true } }] }
    expect(resolveSetupGuardRedirect(catchAll, homeWith(true), false)).toBeUndefined()
  })
})

describe('isWizardSetupPath', () => {
  it('knows the wizard screens and nothing else', () => {
    for (const path of ['/wizard', '/wizard/', '/wizard/general-config', '/wizard/general-config/', '/wizard/summary', '/wizard/panelalpha-connect']) {
      expect(isWizardSetupPath(path)).toBe(true)
    }
    for (const path of ['/', '/projects', '/login', '/setup', '/hub-connected', '/wizard/nope', '/projects/wizard']) {
      expect(isWizardSetupPath(path)).toBe(false)
    }
  })
})

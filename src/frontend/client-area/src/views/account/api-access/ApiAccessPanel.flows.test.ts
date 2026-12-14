import type { UserApiServer } from './user-api.fixtures'
import type { VueWrapper } from '@vue/test-utils'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { api } from '@/shared/api/client'
import { openDialogs } from '@/shared/ui/modal/dialog-shell.fixtures'
import { mountKit } from '@/test/mount-kit'
import ApiAccessPanel from './ApiAccessPanel.vue'
import { activityBody, httpError, requests, serveUserApi, userCallFixture, userTokenFixture } from './user-api.fixtures'

// My Account's API tab on the user API end to end with only the HTTP client mocked: the real user API module, the user-api backend of the API
// pieces and the pieces themselves, against a fake `/api/user-api/*` that keeps the tokens it was given.

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), defaults: { baseURL: 'https://panel.test/api' } },
  apiBaseUrl: () => 'https://panel.test/api',
}))

const writeText = vi.fn<(text: string) => Promise<void>>()

async function mountView (path = '/my-account?tab=api') {
  const pinia = createPinia()
  setActivePinia(pinia)
  window.innerWidth = 1500
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/my-account', name: 'my-account', component: { render: () => null } },
      { path: '/my-account/api/docs', name: 'account-api-docs', component: { render: () => null } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = await mountKit(ApiAccessPanel, { global: { plugins: [pinia, router] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router, alerts: useAlertsStore() }
}

function el<T extends HTMLElement = HTMLElement> (testid: string, root: ParentNode = document): T | null {
  return root.querySelector<T>(`[data-testid="${CSS.escape(testid)}"]`)
}

function text (testid: string, root: ParentNode = document): string {
  return el(testid, root)?.textContent?.trim() ?? ''
}

async function click (testid: string, root: ParentNode = document) {
  const target = el(testid, root)
  if (!target) {
    throw new Error(`no ${testid}`)
  }
  target.click()
  await flushPromises()
}

/** The input of a field (a token row shares `api-token-name` with the dialog's field: the first one with an input). */
function inputOf (testid: string): HTMLInputElement {
  return document.querySelector<HTMLInputElement>(`[data-testid="${CSS.escape(testid)}"] input`)!
}

async function type (testid: string, value: string) {
  const input = inputOf(testid)
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}

async function check (testid: string, value: boolean) {
  const input = inputOf(testid)
  if (input.checked !== value) {
    input.click()
  }
  await flushPromises()
}

/** The VSelect inside the element of `testid` (teleported dialogs included). */
function selectOf (wrapper: VueWrapper, testid: string) {
  const host = el(testid)!
  const select = wrapper.findAllComponents({ name: 'VSelect' }).find(item => host === item.element || host.contains(item.element))
  if (!select) {
    throw new Error(`no select in ${testid}`)
  }
  return select
}

async function choose (wrapper: VueWrapper, testid: string, value: unknown) {
  selectOf(wrapper, testid).vm.$emit('update:modelValue', value)
  await flushPromises()
}

function tab (kind: 'rest' | 'mcp'): HTMLElement {
  return el(`api-tokens-${kind}`)!
}

/** The open menu of a token row's actions, by item test id. */
async function rowMenu (kind: 'rest' | 'mcp', id: number): Promise<string[]> {
  await click('api-token-actions', el(`api-token-${id}`, tab(kind))!)
  const menu = el(`api-token-menu-${id}`)!
  return [...menu.querySelectorAll<HTMLElement>('[data-testid^="api-token-"]')].map(item => item.dataset.testid!)
}

async function rowAction (kind: 'rest' | 'mcp', id: number, action: string) {
  await rowMenu(kind, id)
  await click(action, el(`api-token-menu-${id}`)!)
}

/** The activity log's column keys, left to right. */
function columnHeaders (): string[] {
  return [...document.querySelectorAll<HTMLElement>('[data-testid^="api-activity-column-"]')].map(item => item.dataset.testid!.replace('api-activity-column-', ''))
}

function activityGets (): Array<Record<string, unknown>> {
  return requests('get').filter(([url]) => url === '/user-api/activity').map(([, config]) => (config as { params: Record<string, unknown> }).params)
}

let server: UserApiServer

describe('API page flows over the user API', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    document.body.innerHTML = ''
    writeText.mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    server = serveUserApi()
  })

  afterEach(() => {
    Reflect.deleteProperty(navigator, 'clipboard')
  })

  describe('loading', () => {
    it('reads the status, then the catalogue of each kind on, then the tokens of the open tab', async () => {
      const { wrapper } = await mountView()

      expect(requests('get').map(([url, config]) => [url, (config as { params?: unknown } | undefined)?.params])).toEqual([
        ['/user-api/status', undefined],
        ['/user-api/catalogue', { kind: 'rest' }],
        ['/user-api/catalogue', { kind: 'mcp' }],
        ['/user-api/tokens', { kind: 'rest' }],
      ])
      expect(el('api-tokens-empty', tab('rest'))).not.toBeNull()
      expect(text('api-tokens-empty', tab('rest'))).toContain('settings.api.rest.none')
      wrapper.unmount()
    })

    it('shows the skeleton until the status answers', async () => {
      vi.mocked(api.get).mockReturnValue(new Promise(() => {}))
      const { wrapper } = await mountView()

      expect(el('api-access-skeleton')).not.toBeNull()
      expect(el('api-access-error')).toBeNull()
      wrapper.unmount()
    })

    it('makes a catalogue failure the page\'s error, and Retry loads it all again', async () => {
      server.fail.set('GET /user-api/catalogue', httpError(503, { message: 'The server cannot be reached right now.' }))
      const { wrapper } = await mountView()

      expect(text('api-access-error')).toContain('The server cannot be reached right now.')
      expect(el('api-tokens-rest')).toBeNull()
      await click('api-access-retry')

      expect(el('api-tokens-rest')).not.toBeNull()
      expect(requests('get').filter(([url]) => url === '/user-api/status')).toHaveLength(2)
      wrapper.unmount()
    })

    it('shows a token list error inside its tab with its own Retry', async () => {
      server.tokens = [userTokenFixture()]
      server.fail.set('GET /user-api/tokens', httpError(500, { message: 'Broken' }))
      const { wrapper } = await mountView()

      expect(text('api-tokens-error', tab('rest'))).toContain('Broken')
      expect(el<HTMLButtonElement>('api-token-create', tab('rest'))!.disabled).toBe(true)
      await click('api-tokens-retry', tab('rest'))

      expect(text('api-token-name', el('api-token-3', tab('rest'))!)).toBe('Laptop')
      expect(el<HTMLButtonElement>('api-token-create', tab('rest'))!.disabled).toBe(false)
      wrapper.unmount()
    })

    it('opens the list ?tokens= names, and the REST reference\'s way back (?tokens=rest) on the REST tokens', async () => {
      const mcp = await mountView('/my-account?tab=api&tokens=mcp')
      expect(el('api-tokens-mcp')).not.toBeNull()
      expect(requests('get').at(-1)).toEqual(['/user-api/tokens', { params: { kind: 'mcp' } }])
      mcp.wrapper.unmount()
      document.body.innerHTML = ''

      const back = await mountView('/my-account?tab=api&tokens=rest')
      expect(el('api-tokens-rest')).not.toBeNull()
      back.wrapper.unmount()
    })

    it('opens the first list for a ?tokens= the tab does not have, and keeps the URL in step with the open list', async () => {
      server.status = { rest: { enabled: false }, mcp: { enabled: true } }
      const { wrapper, router } = await mountView('/my-account?tab=api&tokens=rest')

      expect(el('api-tokens-mcp')).not.toBeNull()
      expect(el('api-tokens-rest')).toBeNull()
      await click('api-access-tab-activity')
      expect(router.currentRoute.value.query).toEqual({ tab: 'api', tokens: 'activity' })
      await click('api-access-tab-mcp')
      await vi.waitFor(() => expect(router.currentRoute.value.query).toEqual({ tab: 'api' }))
      wrapper.unmount()
    })

    it('follows the window to the tab it moved to (a swipe), the URL with it', async () => {
      const { wrapper, router } = await mountView()

      wrapper.findComponent({ name: 'VWindow' }).vm.$emit('update:modelValue', 2)
      await flushPromises()
      expect(router.currentRoute.value.query).toEqual({ tab: 'api', tokens: 'activity' })
      expect(activityGets()).toEqual([{ kind: 'rest', page: 1 }])
      wrapper.unmount()
    })
  })

  describe('a REST token', () => {
    it('is created with the operations picked from the user\'s catalogue, and its secret is shown once', async () => {
      const { wrapper } = await mountView()

      await click('api-token-create', tab('rest'))
      expect(text('api-token-modal')).toContain('settings.api.rest.createTitle')
      expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
      expect(text('api-token-access-all')).toBe('settings.api.rest.everything')

      await type('api-token-name', ' CI deploy ')
      await check('api-token-access-some', true)
      expect(document.querySelectorAll('[data-testid^="api-token-permissions-group-"][data-testid$="-level"]').length).toBe(2)
      await check('api-token-permissions-group-read-check', true)
      await click('api-token-submit')

      expect(requests('post')).toEqual([['/user-api/tokens', { kind: 'rest', name: 'CI deploy', permissions: ['GET /projects', 'GET /domains'], expires_in: '90d' }]])
      expect(el('api-token-plain')!.querySelector('input')!.value).toContain('100|secret')
      expect(el('api-token-url')!.querySelector('input')!.value).toBe('https://panel.test/api')
      expect(text('api-token-example')).toBe('curl -H "Authorization: Bearer 100|secret" https://panel.test/api/projects')

      // The secret is not in the list, and the dialog goes only once it is saved.
      const row = el('api-token-100', tab('rest'))!
      expect(text('api-token-name', row)).toBe('CI deploy')
      expect(text('api-token-permissions', row)).toBe('settings.api.rest.count')
      expect(row.textContent).not.toContain('100|secret')
      expect(el<HTMLButtonElement>('api-token-continue')!.disabled).toBe(true)
      await check('api-token-confirm', true)
      await click('api-token-continue')
      expect(openDialogs(wrapper)).toBe(0)

      await click('api-token-create', tab('rest'))
      expect(el('api-token-plain')).toBeNull()
      expect(inputOf('api-token-name').value).toBe('')
      expect(document.body.textContent).not.toContain('100|secret')
      wrapper.unmount()
    })

    it.each([
      ['30d', '30d'],
      ['90d', '90d'],
      ['365d', '365d'],
      ['never', null],
    ])('sends the expiry %s as expires_in %s', async (choice, expiresIn) => {
      const { wrapper } = await mountView()

      await click('api-token-create', tab('rest'))
      expect(selectOf(wrapper, 'api-token-expiry').props('items')).toEqual(['30d', '90d', '365d', 'never'].map(value => ({ title: `settings.api.tokens.expiry.${value}`, value })))
      await type('api-token-name', 'CI')
      await choose(wrapper, 'api-token-expiry', choice)
      await click('api-token-submit')

      expect(requests('post')).toEqual([['/user-api/tokens', { kind: 'rest', name: 'CI', permissions: null, expires_in: expiresIn }]])
      const row = el('api-token-100', tab('rest'))!
      expect(text('api-token-expires', row) === 'settings.api.tokens.expiresNever').toBe(expiresIn === null)
      wrapper.unmount()
    })

    it('copies the secret, the base URL and the example', async () => {
      const { wrapper } = await mountView()

      await click('api-token-server-url-copy', tab('rest'))
      expect(writeText).toHaveBeenLastCalledWith('https://panel.test/api')

      await click('api-token-create', tab('rest'))
      await type('api-token-name', 'CI')
      await click('api-token-submit')
      await click('api-token-plain-copy')
      expect(writeText).toHaveBeenLastCalledWith('100|secret')
      await click('api-token-example-copy')
      expect(writeText).toHaveBeenLastCalledWith('curl -H "Authorization: Bearer 100|secret" https://panel.test/api/projects')
      wrapper.unmount()
    })

    it('shows a 422 under its field and keeps the form, a refused kind as a toast', async () => {
      const { wrapper, alerts } = await mountView()
      const addAlert = vi.spyOn(alerts, 'addAlert')

      server.fail.set('POST /user-api/tokens', httpError(422, { message: 'Invalid.', errors: { name: ['You already have 25 tokens of this kind; revoke or delete one first.'] } }))
      await click('api-token-create', tab('rest'))
      await type('api-token-name', 'CI')
      await click('api-token-submit')
      expect(text('api-token-name')).toContain('You already have 25 tokens of this kind')
      expect(el('api-token-plain')).toBeNull()

      server.fail.set('POST /user-api/tokens', httpError(422, { message: 'Invalid.', errors: { permissions: ['No such operation for your token: GET /nope.'] } }))
      await click('api-token-submit')
      expect(text('api-token-error')).toBe('No such operation for your token: GET /nope.')

      server.fail.set('POST /user-api/tokens', httpError(403, { message: 'The REST API is not available to you.' }))
      await click('api-token-submit')
      expect(addAlert).toHaveBeenLastCalledWith({ success: false, errorMessage: 'The REST API is not available to you.' })
      expect(el('api-token-plain')).toBeNull()
      expect(server.tokens).toEqual([])
      wrapper.unmount()
    })

    it('has its permissions changed from the ones it has, and everything again as null', async () => {
      server.tokens = [userTokenFixture({ permissions: ['GET /projects'] })]
      const { wrapper, alerts } = await mountView()
      const addAlert = vi.spyOn(alerts, 'addAlert')

      expect(text('api-token-permissions', el('api-token-3', tab('rest'))!)).toBe('settings.api.rest.count')
      await rowAction('rest', 3, 'api-token-edit')
      expect(text('api-token-edit-name')).toBe('settings.api.rest.editFor')
      expect(inputOf('api-token-access-some').checked).toBe(true)
      expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
      await click('api-token-permissions-group-read-toggle')
      await check('api-token-permissions-item-GET /domains', true)
      await click('api-token-submit')

      expect(requests('put')).toEqual([['/user-api/tokens/3/permissions', { permissions: ['GET /projects', 'GET /domains'] }]])
      expect(addAlert).toHaveBeenCalledWith({ success: true, successMessage: 'settings.api.tokens.updated' })
      expect(openDialogs(wrapper)).toBe(0)

      await rowAction('rest', 3, 'api-token-edit')
      await check('api-token-access-all', true)
      await click('api-token-submit')
      expect(requests('put').at(-1)).toEqual(['/user-api/tokens/3/permissions', { permissions: null }])
      expect(text('api-token-permissions', el('api-token-3', tab('rest'))!)).toBe('settings.api.tokens.allAllowed')
      wrapper.unmount()
    })

    it('is revoked after the confirmation: the list is read again, and the row keeps only Activity and Delete', async () => {
      server.tokens = [userTokenFixture()]
      const { wrapper } = await mountView()

      expect(await rowMenu('rest', 3)).toEqual(['api-token-edit', 'api-token-activity', 'api-token-revoke', 'api-token-delete'])
      await click('api-token-revoke', el('api-token-menu-3')!)
      expect(text('api-token-revoke-modal')).toContain('settings.api.tokens.revokeText')
      expect(el<HTMLButtonElement>('api-token-confirm-submit')!.disabled).toBe(true)
      await check('api-token-revoke-confirm', true)
      await click('api-token-confirm-submit')

      expect(requests('put')).toEqual([['/user-api/tokens/3/revoke']])
      expect(requests('get').filter(([url]) => url === '/user-api/tokens')).toHaveLength(2)
      const row = el('api-token-3', tab('rest'))!
      expect(text('api-token-status', row)).toBe('settings.api.tokens.status.revoked')
      expect(row.classList).toContain('api-token--inactive')
      expect(await rowMenu('rest', 3)).toEqual(['api-token-activity', 'api-token-delete'])
      wrapper.unmount()
    })

    it('toasts a failed revoke and keeps the dialog open', async () => {
      server.tokens = [userTokenFixture()]
      server.fail.set('PUT /user-api/tokens/3/revoke', httpError(404, { message: 'No query results.' }))
      const { wrapper, alerts } = await mountView()
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await rowAction('rest', 3, 'api-token-revoke')
      await check('api-token-revoke-confirm', true)
      await click('api-token-confirm-submit')

      expect(addAlert).toHaveBeenCalledWith({ success: false, errorMessage: 'No query results.' })
      expect(openDialogs(wrapper)).toBe(1)
      expect(el('api-token-revoke-modal')).not.toBeNull()
      expect(text('api-token-status', el('api-token-3', tab('rest'))!)).toBe('settings.api.tokens.status.active')
      wrapper.unmount()
    })

    it('is deleted after the confirmation and leaves the list', async () => {
      server.tokens = [userTokenFixture(), userTokenFixture({ id: 4, name: 'Old', revoked_at: '2026-11-20T10:00:00Z' })]
      const { wrapper } = await mountView()

      await rowAction('rest', 4, 'api-token-delete')
      expect(text('api-token-delete-modal')).toContain('settings.api.tokens.deleteText')
      await check('api-token-delete-confirm', true)
      await click('api-token-confirm-submit')

      expect(requests('delete')).toEqual([['/user-api/tokens/4']])
      expect(el('api-token-4', tab('rest'))).toBeNull()
      expect(el('api-token-3', tab('rest'))).not.toBeNull()

      await rowAction('rest', 3, 'api-token-delete')
      await check('api-token-delete-confirm', true)
      await click('api-token-confirm-submit')
      expect(el('api-tokens-empty', tab('rest'))).not.toBeNull()
      wrapper.unmount()
    })

    it('lists the tokens sorted, the revoked ones last, with last use, expiry and status', async () => {
      server.tokens = [
        userTokenFixture({ id: 1, name: 'Zed' }),
        userTokenFixture({ id: 2, name: 'Alpha', revoked_at: '2026-11-20T10:00:00Z' }),
        userTokenFixture({ id: 3, name: 'Mid', expires_at: '2026-11-02T10:00:00Z', last_used_at: '2026-11-01T11:00:00Z' }),
        userTokenFixture({ id: 9, kind: 'mcp', name: 'Other kind' }),
      ]
      const { wrapper } = await mountView()

      expect([...tab('rest').querySelectorAll<HTMLElement>('tbody tr')].map(row => text('api-token-name', row))).toEqual(['Mid', 'Zed', 'Alpha'])
      expect(text('api-token-status', el('api-token-3', tab('rest'))!)).toBe('settings.api.tokens.status.expired')
      expect(text('api-token-last-used', el('api-token-1', tab('rest'))!)).toBe('general.never')
      expect(text('api-token-expires', el('api-token-1', tab('rest'))!)).toBe('settings.api.tokens.expiresNever')
      expect(el('api-token-9')).toBeNull()
      // An expired token keeps no Edit: only an active one can be changed.
      expect(await rowMenu('rest', 3)).toEqual(['api-token-activity', 'api-token-delete'])
      wrapper.unmount()
    })
  })

  describe('an MCP token', () => {
    it('is created on the MCP tab with every tool by default (permissions null), with the claude mcp add example', async () => {
      const { wrapper } = await mountView('/my-account?tab=api&tokens=mcp')

      expect(text('api-token-server-url', tab('mcp'))).toBe('https://panel.test/mcp')
      expect(el('api-token-docs', tab('mcp'))).toBeNull()
      await click('api-token-server-url-copy', tab('mcp'))
      expect(writeText).toHaveBeenLastCalledWith('https://panel.test/mcp')
      await click('api-token-create', tab('mcp'))
      expect(text('api-token-modal')).toContain('settings.api.mcp.createTitle')
      expect(text('api-token-access-all')).toBe('settings.api.mcp.everything')
      await type('api-token-name', 'Cursor')
      await click('api-token-submit')

      expect(requests('post')).toEqual([['/user-api/tokens', { kind: 'mcp', name: 'Cursor', permissions: null, expires_in: '90d' }]])
      expect(el('api-token-url')!.querySelector('input')!.value).toBe('https://panel.test/mcp')
      expect(text('api-token-example')).toBe('claude mcp add --transport http panelalpha https://panel.test/mcp --header "Authorization: Bearer 100|secret"')
      expect(text('api-token-name', el('api-token-100', tab('mcp'))!)).toBe('Cursor')
      await click('api-token-example-copy')
      expect(writeText).toHaveBeenLastCalledWith('claude mcp add --transport http panelalpha https://panel.test/mcp --header "Authorization: Bearer 100|secret"')
      wrapper.unmount()
    })

    it('is limited to the tools picked, and changed, revoked and deleted through the same user API routes', async () => {
      const { wrapper } = await mountView('/my-account?tab=api&tokens=mcp')

      await click('api-token-create', tab('mcp'))
      await type('api-token-name', 'Reader')
      await check('api-token-access-some', true)
      expect(document.querySelectorAll('[data-testid^="api-token-permissions-group-"][data-testid$="-level"]').length).toBe(2)
      await check('api-token-permissions-group-read-check', true)
      await click('api-token-submit')
      expect(requests('post').at(-1)).toEqual(['/user-api/tokens', { kind: 'mcp', name: 'Reader', permissions: ['project_list'], expires_in: '90d' }])
      await check('api-token-confirm', true)
      await click('api-token-continue')
      expect(openDialogs(wrapper)).toBe(0)

      await rowAction('mcp', 100, 'api-token-edit')
      // Its only tool is the one read tool: it opens on "Read only".
      expect(inputOf('api-token-access-read').checked).toBe(true)
      await check('api-token-access-some', true)
      await check('api-token-permissions-group-delete-check', true)
      await click('api-token-submit')
      expect(requests('put').at(-1)).toEqual(['/user-api/tokens/100/permissions', { permissions: ['project_list', 'project_delete'] }])
      expect(openDialogs(wrapper)).toBe(0)

      await rowAction('mcp', 100, 'api-token-revoke')
      await check('api-token-revoke-confirm', true)
      await click('api-token-confirm-submit')
      expect(requests('put').at(-1)).toEqual(['/user-api/tokens/100/revoke'])
      expect(openDialogs(wrapper)).toBe(0)

      await rowAction('mcp', 100, 'api-token-delete')
      await check('api-token-delete-confirm', true)
      await click('api-token-confirm-submit')
      expect(requests('delete').at(-1)).toEqual(['/user-api/tokens/100'])
      expect(el('api-tokens-empty', tab('mcp'))).not.toBeNull()
      wrapper.unmount()
    })
  })

  describe('the activity log', () => {
    it('pages through the REST calls, and filters to one token from page 1 again', async () => {
      server.tokens = [userTokenFixture(), userTokenFixture({ id: 4, name: 'CI' })]
      server.activity = params => activityBody([userCallFixture({ id: Number(params.page) * 10, token_id: 3 })], 3)
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(activityGets()).toEqual([{ kind: 'rest', page: 1 }])
      expect(el('api-activity-row-10')).not.toBeNull()
      el('api-activity-pagination')!.querySelector<HTMLElement>('[data-page="2"]')!.click()
      await flushPromises()
      expect(activityGets().at(-1)).toEqual({ kind: 'rest', page: 2 })
      expect(el('api-activity-row-20')).not.toBeNull()

      expect(selectOf(wrapper, 'api-activity-filter').props('items')).toEqual([
        { value: 'all', title: 'settings.api.activity.allTokens' },
        { value: 'token:4', title: 'CI' },
        { value: 'token:3', title: 'Laptop' },
      ])
      await choose(wrapper, 'api-activity-filter', 'token:4')
      expect(activityGets().at(-1)).toEqual({ kind: 'rest', page: 1, token_ids: [4] })

      await choose(wrapper, 'api-activity-filter', null)
      expect(activityGets().at(-1)).toEqual({ kind: 'rest', page: 1 })
      wrapper.unmount()
    })

    it('shows a REST call with its method, path, operation, status and duration, and no Server column for one server and the panel', async () => {
      server.tokens = [userTokenFixture()]
      server.activity = () => activityBody([
        userCallFixture({ id: 1, engine_id: 2, project: 'shop', method: 'delete', path: '/projects/7', operation: 'DELETE /projects/{id}', status: '404', duration_ms: 1500 }),
        userCallFixture({ id: 2, engine_id: 0, operation: null, method: 'GET', path: '/nope', status: '404' }),
      ])
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(columnHeaders()).toEqual(['time', 'token', 'method', 'path', 'operation', 'status', 'duration'])
      expect(el('api-activity-server')).toBeNull()
      const first = el('api-activity-row-1')!
      expect(first.textContent).toContain('DELETE')
      expect(first.textContent).toContain('/projects/7')
      expect(first.textContent).toContain('1.5 s')
      expect(el('api-activity-row-2')!.textContent).toContain('GET /nope')
      wrapper.unmount()
    })

    it('adds the Server column once the calls went to two real servers, the panel\'s own calls naming none', async () => {
      server.tokens = [userTokenFixture()]
      server.activity = () => activityBody([
        userCallFixture({ id: 1, engine_id: 1 }),
        userCallFixture({ id: 2, engine_id: 0 }),
        userCallFixture({ id: 3, engine_id: 2 }),
      ])
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(columnHeaders()).toEqual(['time', 'token', 'server', 'method', 'path', 'operation', 'status', 'duration'])
      expect(text('api-activity-server', el('api-activity-row-1')!)).toBe('1')
      expect(text('api-activity-server', el('api-activity-row-2')!)).toBe('—')
      expect(text('api-activity-server', el('api-activity-row-3')!)).toBe('2')
      wrapper.unmount()
    })

    it('switches to the MCP calls with their own tokens, tools and errors, and the paid empty text', async () => {
      server.tokens = [userTokenFixture(), userTokenFixture({ id: 5, kind: 'mcp', name: 'Cursor' })]
      server.activity = params => params.kind === 'mcp'
        ? activityBody([userCallFixture({ id: 7, kind: 'mcp', token_id: 5, token_name: 'Cursor', operation: 'project_delete', method: 'POST', path: '/mcp', status: 'error', error_message: 'No such project' })])
        : activityBody([])
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(text('api-activity-empty')).toContain('settings.api.rest.activityNoneDesc')
      await click('api-access-activity-kind-mcp')

      expect(requests('get').findLast(([url]) => url === '/user-api/tokens')).toEqual(['/user-api/tokens', { params: { kind: 'mcp' } }])
      expect(activityGets().at(-1)).toEqual({ kind: 'mcp', page: 1 })
      expect(columnHeaders()).toEqual(['time', 'token', 'tool', 'project', 'status', 'error'])
      const row = el('api-activity-row-7')!
      expect(text('api-activity-token', row)).toBe('Cursor')
      expect(row.textContent).toContain('No such project')
      expect(row.textContent).toContain('settings.api.activity.status.error')

      server.activity = () => activityBody([])
      await click('api-access-activity-kind-rest')
      await click('api-access-activity-kind-mcp')
      expect(text('api-activity-empty')).toContain('apiAccess.mcp.activityNoneDesc')
      wrapper.unmount()
    })

    it('has no kind tabs when only one kind is on', async () => {
      server.status = { rest: { enabled: false }, mcp: { enabled: true } }
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(el('api-access-activity-kinds')).toBeNull()
      expect(activityGets()).toEqual([{ kind: 'mcp', page: 1 }])
      wrapper.unmount()
    })

    it('opens an MCP token\'s calls from its row on the MCP kind, and a second click on the same token opens them again', async () => {
      server.tokens = [userTokenFixture(), userTokenFixture({ id: 5, kind: 'mcp', name: 'Cursor' })]
      const { wrapper, router } = await mountView('/my-account?tab=api&tokens=mcp')

      await rowAction('mcp', 5, 'api-token-activity')
      expect(router.currentRoute.value.query).toEqual({ tab: 'api', tokens: 'activity' })
      expect(activityGets().at(-1)).toEqual({ kind: 'mcp', page: 1, token_ids: [5] })
      expect(selectOf(wrapper, 'api-activity-filter').props('modelValue')).toBe('token:5')

      // Every call of the kind again, then the token once more from its row.
      await choose(wrapper, 'api-activity-filter', 'all')
      await click('api-access-tab-mcp')
      await rowAction('mcp', 5, 'api-token-activity')
      expect(activityGets().at(-1)).toEqual({ kind: 'mcp', page: 1, token_ids: [5] })

      // Another kind is every call of that kind.
      await click('api-access-activity-kind-rest')
      expect(activityGets().at(-1)).toEqual({ kind: 'rest', page: 1 })
      wrapper.unmount()
    })

    it('names the tokens as the token tabs left them when the log is shown again', async () => {
      server.tokens = [userTokenFixture({ id: 4, name: 'Old' })]
      server.activity = () => activityBody([userCallFixture({ id: 1, token_id: 4, token_name: 'Old' }), userCallFixture({ id: 2, token_id: 100, token_name: 'CI' })])
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(text('api-activity-token', el('api-activity-row-1')!)).toBe('Old')
      await click('api-access-tab-rest')
      await click('api-token-create', tab('rest'))
      await type('api-token-name', 'CI')
      await click('api-token-submit')
      await check('api-token-confirm', true)
      await click('api-token-continue')
      await rowAction('rest', 4, 'api-token-delete')
      await check('api-token-delete-confirm', true)
      await click('api-token-confirm-submit')

      await click('api-access-tab-activity')
      expect(text('api-activity-token', el('api-activity-row-2')!)).toBe('CI')
      expect(text('api-activity-token', el('api-activity-row-1')!)).toBe('settings.api.activity.deletedToken')
      expect(selectOf(wrapper, 'api-activity-filter').props('items')).toEqual([
        { value: 'all', title: 'settings.api.activity.allTokens' },
        { value: 'token:100', title: 'CI' },
        { value: 'token:4', title: 'settings.api.activity.deletedToken' },
      ])
      wrapper.unmount()
    })

    it('shows the tokens error of the log with its own Retry', async () => {
      server.fail.set('GET /user-api/tokens', httpError(500, { message: 'Broken' }))
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(text('api-access-activity-error')).toContain('Broken')
      expect(activityGets()).toEqual([])
      await click('api-access-activity-retry')
      expect(el('api-access-activity-error')).toBeNull()
      expect(activityGets()).toEqual([{ kind: 'rest', page: 1 }])
      wrapper.unmount()
    })

    it('opens a token\'s calls on its own kind when the log was showing the other one', async () => {
      server.tokens = [userTokenFixture(), userTokenFixture({ id: 5, kind: 'mcp', name: 'Cursor' })]
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')
      expect(activityGets()).toEqual([{ kind: 'rest', page: 1 }])

      await click('api-access-tab-mcp')
      await rowAction('mcp', 5, 'api-token-activity')

      expect(el('api-access-activity-kind-mcp')!.getAttribute('aria-selected')).toBe('true')
      expect(activityGets().at(-1)).toEqual({ kind: 'mcp', page: 1, token_ids: [5] })
      expect(selectOf(wrapper, 'api-activity-filter').props('modelValue')).toBe('token:5')
      wrapper.unmount()
    })

    it('leaves a failed tokens read and its Retry be when the log is shown again', async () => {
      server.fail.set('GET /user-api/tokens', httpError(500, { message: 'Broken' }))
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')
      expect(text('api-access-activity-error')).toContain('Broken')

      await click('api-access-tab-rest')
      const reads = requests('get').filter(([url]) => url === '/user-api/tokens').length
      await click('api-access-tab-activity')

      expect(requests('get').filter(([url]) => url === '/user-api/tokens')).toHaveLength(reads)
      expect(text('api-access-activity-error')).toContain('Broken')
      expect(el('api-access-activity-retry')).not.toBeNull()
      wrapper.unmount()
    })

    it('shows a log error with its own Retry', async () => {
      server.fail.set('GET /user-api/activity', httpError(500, { message: 'Log down' }))
      const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

      expect(text('api-activity-error')).toContain('Log down')
      await click('api-activity-retry')
      expect(el('api-activity-error')).toBeNull()
      expect(el('api-activity-empty')).not.toBeNull()
      wrapper.unmount()
    })
  })
})

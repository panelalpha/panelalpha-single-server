import type { ApiAccess } from '@/entities/api-access/api-access.api'
import type { ApiKind } from '@/entities/api-access/token-api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { getApiAccess, updateApiAccess } from '@/entities/api-access/api-access.api'
import { accessFixture, activityPage, mcpActivityFixture, mcpTokenFixture, restActivityFixture, tokenFixture } from '@/entities/api-access/api-access.fixtures'
import { listTokenActivity, listTokens } from '@/entities/mcp/mcp.api'
import { listUserApiActivity, listUserApiTokens } from '@/entities/user-api/user-api.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import ApiSettings from './ApiSettings.vue'

vi.mock('@/entities/api-access/api-access.api', () => ({
  getApiAccess: vi.fn(),
  updateApiAccess: vi.fn(),
}))
vi.mock('@/entities/user-api/user-api.api', () => ({
  listUserApiTokens: vi.fn(),
  createUserApiToken: vi.fn(),
  listUserApiProjects: vi.fn(async () => []),
  updateUserApiTokenPermissions: vi.fn(),
  revokeUserApiToken: vi.fn(),
  deleteUserApiToken: vi.fn(),
  listUserApiActivity: vi.fn(),
}))

vi.mock('@/entities/mcp/mcp.api', () => ({
  listTokens: vi.fn(),
  createToken: vi.fn(),
  updateTokenCommands: vi.fn(),
  revokeToken: vi.fn(),
  deleteToken: vi.fn(),
  listTokenActivity: vi.fn(),
}))

vi.mock('@/entities/mcp/mcp-url', () => ({ mcpServerUrl: () => 'https://panel.test/mcp' }))

const KINDS: ApiKind[] = ['mcp', 'rest']

async function mountSettings (path = '/my-account?tab=api') {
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
  const replace = vi.spyOn(router, 'replace')
  const wrapper = await mountKit(ApiSettings, { global: { plugins: [pinia, router] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router, replace, alerts: useAlertsStore() }
}

function el<T extends HTMLElement = HTMLElement> (testid: string, root: ParentNode = document): T | null {
  return root.querySelector<T>(`[data-testid="${CSS.escape(testid)}"]`)
}

function text (testid: string, root: ParentNode = document): string {
  return el(testid, root)?.textContent?.trim() ?? ''
}

function tab (kind: ApiKind): HTMLElement {
  return el(`api-tokens-${kind}`)!
}

async function click (testid: string, root: ParentNode = document) {
  el(testid, root)!.click()
  await flushPromises()
}

async function setSwitch (testid: string, value: boolean) {
  const input = document.querySelector<HTMLInputElement>(`[data-testid="${CSS.escape(testid)}"] input`)!
  if (input.checked !== value) {
    input.click()
  }
  await flushPromises()
}

async function openTab (kind: ApiKind) {
  if (kind === 'rest') {
    await click('api-tab-rest')
  }
}

function enabled (kind: ApiKind): boolean {
  return el(`api-${kind}-enabled`)!.querySelector('input')!.checked
}

function defaults () {
  vi.mocked(getApiAccess).mockResolvedValue(accessFixture())
  vi.mocked(listUserApiTokens).mockResolvedValue([])
  vi.mocked(listTokens).mockResolvedValue([])
  vi.mocked(listTokenActivity).mockResolvedValue(activityPage([]))
  vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([]))
}

describe('ApiSettings switches', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    defaults()
  })

  it('shows a flat row with a title, one line and a switch for the REST API and for MCP, nothing else and no card in the card', async () => {
    const { wrapper } = await mountSettings()

    expect(el('api-settings')!.querySelectorAll('.settings-section')).toHaveLength(2)
    expect(el('api-settings')!.querySelector('.setting-card')).toBeNull()
    expect(el('api-settings')!.querySelector('.v-card.elevation-4')).toBeNull()
    for (const kind of KINDS) {
      const row = el(`api-status-${kind}`)!
      expect(row.classList).toContain('api-status')
      expect(row.closest('.settings-section')).not.toBeNull()
      expect(text('api-switch-title', row)).toBe(`settings.api.${kind}.title`)
      expect(text('api-switch-description', row)).toBe(`settings.api.${kind}.description`)
      expect(row.querySelector(`[data-testid="api-${CSS.escape(kind)}-enabled"]`)).not.toBeNull()
      expect(row.querySelectorAll('button')).toHaveLength(0)
      expect(enabled(kind)).toBe(true)
    }
    expect([...document.querySelectorAll('[data-testid^="api-status-"]')].map(card => (card as HTMLElement).dataset.testid)).toEqual(['api-status-mcp', 'api-status-rest'])
    wrapper.unmount()
  })

  it.each(KINDS)('turns %s off at once with a spinner, saves only its own field and says the calls are refused in its tab', async kind => {
    let answer: (value: ApiAccess) => void = () => {}
    vi.mocked(updateApiAccess).mockReturnValue(new Promise(resolve => {
      answer = resolve
    }))
    const { wrapper, alerts } = await mountSettings(`/my-account?tab=api&tokens=${kind}`)
    const addAlert = vi.spyOn(alerts, 'addAlert')
    expect(el('api-tokens-off', tab(kind))).toBeNull()

    await click(`api-${kind}-enabled`)
    expect(updateApiAccess).toHaveBeenCalledExactlyOnceWith(kind === 'mcp' ? { mcp_enabled: false } : { rest_enabled: false })
    expect(el(`api-${kind}-enabled`)!.querySelector('.v-progress-circular')).not.toBeNull()
    expect(enabled(kind)).toBe(false)
    expect(enabled(kind === 'mcp' ? 'rest' : 'mcp')).toBe(true)

    answer(accessFixture({ [kind]: { enabled: false } }))
    await flushPromises()
    expect(addAlert).toHaveBeenCalledWith({ success: true, successMessage: `settings.api.${kind}.turnedOff` })
    expect(el(`api-${kind}-enabled`)!.querySelector('.v-progress-circular')).toBeNull()
    expect(text('api-tokens-off', tab(kind))).toBe(`settings.api.${kind}.offNote`)
    wrapper.unmount()
  })

  it.each(KINDS)('turns %s back on', async kind => {
    vi.mocked(getApiAccess).mockResolvedValue(accessFixture({ [kind]: { enabled: false } }))
    vi.mocked(updateApiAccess).mockResolvedValue(accessFixture())
    const { wrapper, alerts } = await mountSettings(`/my-account?tab=api&tokens=${kind}`)
    const addAlert = vi.spyOn(alerts, 'addAlert')
    expect(enabled(kind)).toBe(false)
    expect(text('api-tokens-off', tab(kind))).toBe(`settings.api.${kind}.offNote`)

    await click(`api-${kind}-enabled`)

    expect(updateApiAccess).toHaveBeenCalledExactlyOnceWith(kind === 'mcp' ? { mcp_enabled: true } : { rest_enabled: true })
    expect(addAlert).toHaveBeenCalledWith({ success: true, successMessage: `settings.api.${kind}.turnedOn` })
    expect(enabled(kind)).toBe(true)
    expect(el('api-tokens-off', tab(kind))).toBeNull()
    wrapper.unmount()
  })

  it.each(KINDS)('puts the %s switch back and shows the error when the save fails', async kind => {
    vi.mocked(updateApiAccess).mockRejectedValue({ response: { status: 500, data: { message: 'Broken' } } })
    const { wrapper, alerts } = await mountSettings()
    const addAlert = vi.spyOn(alerts, 'addAlert')

    await click(`api-${kind}-enabled`)

    expect(addAlert).toHaveBeenCalledWith({ success: false, errorMessage: 'Broken' })
    expect(enabled(kind)).toBe(true)
    expect(el(`api-${kind}-enabled`)!.querySelector('.v-progress-circular')).toBeNull()
    wrapper.unmount()
  })

  it('shows the load error and tries again', async () => {
    vi.mocked(getApiAccess).mockRejectedValueOnce({ response: { status: 503, data: { message: 'Engine down' } } }).mockResolvedValue(accessFixture())
    const { wrapper } = await mountSettings()

    expect(text('api-settings-error')).toContain('Engine down')
    expect(el('api-status-rest')).toBeNull()

    await click('api-settings-retry')
    expect(el('api-status-rest')).not.toBeNull()
    expect(el('api-tokens-mcp')).not.toBeNull()
    wrapper.unmount()
  })
})

describe('ApiSettings token tabs', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    defaults()
    vi.mocked(listUserApiTokens).mockResolvedValue([tokenFixture()])
    vi.mocked(listTokens).mockResolvedValue([mcpTokenFixture()])
  })

  it('opens MCP first and reads the REST tokens only when REST opens', async () => {
    const { wrapper, replace } = await mountSettings()

    expect([...document.querySelectorAll('[data-testid="api-token-tabs-strip"] .v-tab')].map(node => node.textContent!.trim())).toEqual(['settings.api.tabs.mcp', 'settings.api.tabs.rest'])
    expect(el('api-tab-mcp')!.classList).toContain('v-tab--selected')
    expect(text('api-token-name', el('api-token-7', tab('mcp'))!)).toBe('Cursor')
    expect(el('api-tokens-rest')).toBeNull()
    expect(listUserApiTokens).not.toHaveBeenCalled()
    expect(listUserApiActivity).not.toHaveBeenCalled()
    expect(replace).not.toHaveBeenCalled()

    await click('api-tab-rest')
    expect(el('api-tab-rest')!.classList).toContain('v-tab--selected')
    expect(el('api-token-1', tab('rest'))).not.toBeNull()
    expect(listUserApiTokens).toHaveBeenCalledOnce()
    expect(replace).toHaveBeenLastCalledWith({ query: { tab: 'api', tokens: 'rest' } })
    await replace.mock.results.at(-1)!.value
    await flushPromises()

    await click('api-tab-mcp')
    expect(replace).toHaveBeenLastCalledWith({ query: { tab: 'api' } })
    wrapper.unmount()
  })

  it('opens REST for ?tokens=rest and follows the query while mounted', async () => {
    const { wrapper, router, replace } = await mountSettings('/my-account?tab=api&tokens=rest')

    expect(el('api-tab-rest')!.classList).toContain('v-tab--selected')
    expect(replace).not.toHaveBeenCalled()

    await router.push('/my-account?tab=api')
    await flushPromises()
    expect(el('api-tab-mcp')!.classList).toContain('v-tab--selected')
    wrapper.unmount()
  })

  it.each(KINDS)('builds the %s tab like the other: toolbar, address with copy, the same columns, the activity below', async kind => {
    const { wrapper } = await mountSettings()
    await openTab(kind)
    const root = tab(kind)

    expect(el('api-token-configure', root)).toBeNull()
    expect(text('api-token-create', root)).toBe('settings.api.tokens.create')
    expect(text('api-token-server-url', root)).toBe(kind === 'mcp' ? 'https://panel.test/mcp' : 'https://panel.test/api')
    expect(el('api-token-server-url-copy', root)).not.toBeNull()
    expect([...root.querySelectorAll('[data-testid="api-tokens-table"] thead th')].map(th => th.textContent!.trim())).toEqual([
      'settings.api.tokens.column.name',
      'settings.api.tokens.column.permissions',
      'settings.api.tokens.column.projects',
      'settings.api.tokens.column.lastUsed',
      'settings.api.tokens.column.expires',
      'settings.api.tokens.column.status',
      'settings.api.tokens.column.actions',
    ])
    const row = root.querySelector<HTMLElement>('[data-testid="api-tokens-table"] tbody tr')!
    expect(text('api-token-permissions', row)).toBe('settings.api.tokens.allAllowed')
    expect(text('api-token-last-used', row)).toBe('general.never')
    expect(text('api-token-expires', row)).toBe('settings.api.tokens.expiresNever')
    expect(text('api-token-status', row)).toBe('settings.api.tokens.status.active')
    expect(el('api-activity', root)).not.toBeNull()
    expect(el('api-tokens-off', root)).toBeNull()
    wrapper.unmount()
  })

  it.each(KINDS)('offers Edit permissions, Activity, Revoke and Delete in the %s row menu, Activity and Delete for a revoked token', async kind => {
    const revoked = '2026-11-02T10:00:00Z'
    vi.mocked(listTokens).mockResolvedValue([mcpTokenFixture({ id: 1, name: 'Live' }), mcpTokenFixture({ id: 2, name: 'Old', revoked_at: revoked })])
    vi.mocked(listUserApiTokens).mockResolvedValue([tokenFixture({ id: 1, name: 'Live' }), tokenFixture({ id: 2, name: 'Old', revoked_at: revoked })])
    const { wrapper } = await mountSettings()
    await openTab(kind)

    await click('api-token-actions', el('api-token-1', tab(kind))!)
    expect([...el('api-token-menu-1')!.querySelectorAll('[data-testid^="api-token-"]')].map(item => (item as HTMLElement).dataset.testid)).toEqual(['api-token-edit', 'api-token-activity', 'api-token-revoke', 'api-token-delete'])
    await click('api-token-edit', el('api-token-menu-1')!)
    expect(el('api-token-modal')).not.toBeNull()
    expect(text('api-token-edit-name')).toBe(`settings.api.${kind}.editFor`)

    await click('api-token-actions', el('api-token-2', tab(kind))!)
    expect([...el('api-token-menu-2')!.querySelectorAll('[data-testid^="api-token-"]')].map(item => (item as HTMLElement).dataset.testid)).toEqual(['api-token-activity', 'api-token-delete'])
    await click('api-token-delete', el('api-token-menu-2')!)
    expect(el('api-token-delete-modal')).not.toBeNull()
    wrapper.unmount()
  })

  it.each(KINDS)('draws the %s row menu as one line per action, the icon left of its label, only Delete in the error colour', async kind => {
    vi.mocked(listTokens).mockResolvedValue([mcpTokenFixture({ id: 1, name: 'Live' })])
    vi.mocked(listUserApiTokens).mockResolvedValue([tokenFixture({ id: 1, name: 'Live' })])
    const { wrapper } = await mountSettings()
    await openTab(kind)

    await click('api-token-actions', el('api-token-1', tab(kind))!)
    const menu = el('api-token-menu-1')!
    expect(menu.classList).toContain('row-actions-menu')
    const items = [...menu.querySelectorAll<HTMLElement>('.v-list-item')]
    expect(items).toHaveLength(4)
    for (const item of items) {
      expect(item.querySelector('.v-list-item__prepend > .v-icon')).not.toBeNull()
      expect(item.querySelector('.v-list-item__content > .v-list-item-title')).not.toBeNull()
      expect(item.querySelector('.v-list-item__content .v-icon')).toBeNull()
      expect(item.classList.contains('text-primary')).toBe(false)
      expect(item.classList.contains('text-warning')).toBe(false)
    }
    expect(items.map(item => item.classList.contains('text-error'))).toEqual([false, false, false, true])
    expect(items.map(item => item.querySelector('.v-list-item-title')!.textContent!.trim())).toEqual([
      'settings.api.tokens.edit',
      'settings.api.tokens.activity',
      'button.connectAi.revoke',
      'button.delete',
    ])
    expect(el('api-token-actions', el('api-token-1', tab(kind))!)!.getAttribute('aria-label')).toBe('settings.api.tokens.actions')
    wrapper.unmount()
  })

  it('leaves the documentation link to the API tab\'s heading', async () => {
    const { wrapper } = await mountSettings()
    expect(el('api-token-docs', tab('mcp'))).toBeNull()

    await openTab('rest')
    expect(el('api-token-docs', tab('rest'))).toBeNull()
    wrapper.unmount()
  })

  it.each(KINDS)('opens the %s activity of one token from its row menu', async kind => {
    vi.mocked(listTokens).mockResolvedValue([mcpTokenFixture({ id: 3, name: 'Laptop' })])
    vi.mocked(listUserApiTokens).mockResolvedValue([tokenFixture({ id: 3, name: 'Laptop' })])
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([mcpActivityFixture({ token_id: 3, token_name: 'Laptop' })]))
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([restActivityFixture({ token_id: 3, token_name: 'Laptop' })]))
    // Connect AI's log takes the query; the user API's its kind first.
    const list = kind === 'mcp' ? listTokenActivity : listUserApiActivity
    const args = (query: Record<string, unknown>) => (kind === 'mcp' ? [query] : ['rest', query])
    const { wrapper } = await mountSettings()
    await openTab(kind)
    expect(list).toHaveBeenLastCalledWith(...args({ page: 1 }))
    expect(text('api-activity-token', el('api-activity', tab(kind))!)).toBe('Laptop')

    await click('api-token-actions', el('api-token-3', tab(kind))!)
    await click('api-token-activity', el('api-token-menu-3')!)

    expect(list).toHaveBeenLastCalledWith(...args({ page: 1, token_ids: [3] }))
    wrapper.unmount()
  })

  it.each(KINDS)('shows the %s empty state and keeps Create token', async kind => {
    vi.mocked(listTokens).mockResolvedValue([])
    vi.mocked(listUserApiTokens).mockResolvedValue([])
    const { wrapper } = await mountSettings()
    await openTab(kind)

    expect(text('api-tokens-empty', tab(kind))).toContain(`settings.api.${kind}.none`)
    expect(text('api-tokens-empty', tab(kind))).toContain(`settings.api.${kind}.noneDesc`)
    expect(el<HTMLButtonElement>('api-token-create', tab(kind))!.disabled).toBe(false)
    wrapper.unmount()
  })

  it.each(KINDS)('lists any number of %s tokens and still offers Create token', async kind => {
    vi.mocked(listTokens).mockResolvedValue(Array.from({ length: 30 }, (_, index) => mcpTokenFixture({ id: index + 1, name: `Token ${index + 1}` })))
    vi.mocked(listUserApiTokens).mockResolvedValue(Array.from({ length: 30 }, (_, index) => tokenFixture({ id: index + 1, name: `Token ${index + 1}` })))
    const { wrapper } = await mountSettings()
    await openTab(kind)

    expect(tab(kind).querySelectorAll('[data-testid="api-tokens-table"] tbody tr')).toHaveLength(30)
    await click('api-token-create', tab(kind))
    expect(text('api-token-modal')).toContain(`settings.api.${kind}.createTitle`)
    wrapper.unmount()
  })

  it.each(KINDS)('shows a %s token list error with its own retry', async kind => {
    vi.mocked(listTokens).mockRejectedValueOnce({ response: { status: 500, data: { message: 'Broken' } } }).mockResolvedValue([mcpTokenFixture({ id: 1 })])
    vi.mocked(listUserApiTokens).mockRejectedValueOnce({ response: { status: 500, data: { message: 'Broken' } } }).mockResolvedValue([tokenFixture({ id: 1 })])
    const { wrapper } = await mountSettings()
    await openTab(kind)

    expect(text('api-tokens-error', tab(kind))).toContain('Broken')
    await click('api-tokens-retry', tab(kind))
    expect(el('api-token-1', tab(kind))).not.toBeNull()
    wrapper.unmount()
  })

  it('lists the REST tokens sorted with their permissions, projects, last use, expiry and status', async () => {
    vi.mocked(listUserApiTokens).mockResolvedValue([
      tokenFixture({ id: 1, name: 'Deploy', permissions: ['GET /projects'], projects: ['shop'], last_used_at: '2026-11-20T10:00:00Z', expires_at: '2027-02-01T10:00:00Z' }),
      tokenFixture({ id: 2, name: 'Old', revoked_at: '2026-11-02T10:00:00Z' }),
      tokenFixture({ id: 3, name: 'All' }),
    ])
    const { wrapper } = await mountSettings('/my-account?tab=api&tokens=rest')

    expect([...tab('rest').querySelectorAll('[data-testid="api-tokens-table"] tbody tr')].map(row => (row as HTMLElement).dataset.testid)).toEqual(['api-token-3', 'api-token-1', 'api-token-2'])
    expect(text('api-token-permissions', el('api-token-1', tab('rest'))!)).toBe('settings.api.rest.count')
    expect(text('api-token-projects', el('api-token-1', tab('rest'))!)).toBe('shop')
    expect(text('api-token-projects', el('api-token-3', tab('rest'))!)).toBe('settings.api.tokens.allProjects')
    expect(text('api-token-status', el('api-token-2', tab('rest'))!)).toBe('settings.api.tokens.status.revoked')
    wrapper.unmount()
  })
})

describe('ApiSettings per-token permissions', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    defaults()
  })

  it.each(KINDS)('has no global allowed list in the %s tab: no Configure button, no allowed dialog', async kind => {
    vi.mocked(listTokens).mockResolvedValue([mcpTokenFixture({ id: 1 })])
    vi.mocked(listUserApiTokens).mockResolvedValue([tokenFixture({ id: 1 })])
    const { wrapper } = await mountSettings()
    await openTab(kind)

    expect(el('api-token-configure')).toBeNull()
    expect(document.querySelector('[data-testid^="api-allowed-"]')).toBeNull()
    expect([...tab(kind).querySelectorAll('.api-tokens__buttons button')].map(button => (button as HTMLElement).dataset.testid)).toEqual(['api-token-create'])
    wrapper.unmount()
  })

  it.each(KINDS)('picks the permissions of a new %s token from the whole catalogue, all of it by default', async kind => {
    const { wrapper } = await mountSettings()
    await openTab(kind)

    await click('api-token-create', tab(kind))
    expect(el('api-token-access-all')!.querySelector('input')!.checked).toBe(true)
    await setSwitch('api-token-access-some', true)
    expect(document.querySelectorAll('[data-testid^="api-token-permissions-group-"][data-testid$="-level"]').length).toBe(2)
    expect(el('api-token-permissions-group-delete')).not.toBeNull()
    wrapper.unmount()
  })

  it('never sends an allowed list: the switches send only their own field', async () => {
    vi.mocked(updateApiAccess).mockResolvedValue(accessFixture())
    const { wrapper } = await mountSettings()

    await click('api-mcp-enabled')
    await click('api-rest-enabled')

    const bodies = vi.mocked(updateApiAccess).mock.calls.map(([body]) => body)
    expect(bodies).toEqual([{ mcp_enabled: false }, { rest_enabled: false }])
    expect(bodies.flatMap(body => Object.keys(body)).filter(key => key.endsWith('_allowed'))).toEqual([])
    wrapper.unmount()
  })

  it('offers Edit only for the projects on an Engine too old to list operations, and no allowed list either', async () => {
    const old = accessFixture({ rest: { catalog_available: false }, catalog: { mcp: [], rest: [] } })
    vi.mocked(getApiAccess).mockResolvedValue(old)
    vi.mocked(listUserApiTokens).mockResolvedValue([tokenFixture(), tokenFixture({ id: 2, name: 'Assistant', oauth: true })])
    const { wrapper } = await mountSettings('/my-account?tab=api&tokens=rest')

    await click('api-token-actions', el('api-token-2', tab('rest'))!)
    expect(el('api-token-menu-2')!.querySelector('[data-testid="api-token-edit"]')).toBeNull()
    await click('api-token-actions', el('api-token-1', tab('rest'))!)
    expect(el('api-token-menu-1')!.querySelector('[data-testid="api-token-edit"]')).not.toBeNull()
    expect(el('api-token-menu-1')!.querySelector('[data-testid="api-token-activity"]')).not.toBeNull()
    expect(el('api-token-configure', tab('rest'))).toBeNull()
    expect(updateApiAccess).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})

import type { UserApiActivity, UserApiToken } from '@/entities/user-api/user-api.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import {
  createUserApiToken,
  getUserApiMcpCatalogue,
  getUserApiRestCatalogue,
  getUserApiStatus,
  listUserApiActivity,
  listUserApiTokens,
} from '@/entities/user-api/user-api.api'
import { SINGLE_SERVER_CAPABILITIES } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import ApiAccessPanel from './ApiAccessPanel.vue'

vi.mock('@/entities/user-api/user-api.api', () => ({
  getUserApiStatus: vi.fn(),
  getUserApiRestCatalogue: vi.fn(),
  getUserApiMcpCatalogue: vi.fn(),
  listUserApiTokens: vi.fn(),
  createUserApiToken: vi.fn(),
  listUserApiProjects: vi.fn(async () => []),
  updateUserApiTokenPermissions: vi.fn(),
  revokeUserApiToken: vi.fn(),
  deleteUserApiToken: vi.fn(),
  listUserApiActivity: vi.fn(),
  userApiRestUrl: () => 'https://panel.test/api',
}))

vi.mock('@/entities/mcp/mcp-url', () => ({ mcpServerUrl: () => 'https://panel.test/mcp' }))

const REST_CATALOGUE = [
  { key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read' as const, deletes: false, project_scoped: true, summary: 'List your projects' },
]
const MCP_CATALOGUE = [
  { name: 'project_list', toolset: 'projects', method: 'GET', access: 'read' as const, deletes: false, project_scoped: true, summary: 'List your projects' },
]

function token (overrides: Partial<UserApiToken> = {}): UserApiToken {
  return {
    id: 3,
    kind: 'rest',
    name: 'Laptop',
    permissions: null,
    expires_at: null,
    last_used_at: null,
    revoked_at: null,
    created_at: '2026-11-01T10:00:00Z',
    ...overrides,
  }
}

function call (overrides: Partial<UserApiActivity> = {}): UserApiActivity {
  return {
    id: 1,
    kind: 'rest',
    token_id: 3,
    token_name: 'Laptop',
    engine_id: 1,
    project: null,
    operation: 'GET /projects',
    method: 'GET',
    path: '/projects',
    status: '200',
    error_message: null,
    duration_ms: 40,
    ip: null,
    created_at: '2026-11-24T10:00:00Z',
    ...overrides,
  }
}

const page = (data: UserApiActivity[]) => ({ data, meta: { current_page: 1, last_page: 1, per_page: 20, total: data.length } })

function onFor (rest: boolean, mcp: boolean) {
  vi.mocked(getUserApiStatus).mockResolvedValue({ rest: { enabled: rest }, mcp: { enabled: mcp } })
}

async function mountView (path = '/my-account?tab=api') {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().home = { app: { capabilities: { ...SINGLE_SERVER_CAPABILITIES, account_api: 'user', api_reference: true } } } as never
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
  return { wrapper, router }
}

function el<T extends HTMLElement = HTMLElement> (testid: string, root: ParentNode = document): T | null {
  return root.querySelector<T>(`[data-testid="${CSS.escape(testid)}"]`)
}

function text (testid: string, root: ParentNode = document): string {
  return el(testid, root)?.textContent?.trim() ?? ''
}

async function click (testid: string, root: ParentNode = document) {
  el(testid, root)!.click()
  await flushPromises()
}

/** The tabs of the panel, in order. */
function tabs (): string[] {
  return [...document.querySelectorAll<HTMLElement>('[data-testid^="api-access-tab-"]')].map(item => item.dataset.testid!.replace('api-access-tab-', ''))
}

describe('ApiAccessPanel', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    document.body.innerHTML = ''
    vi.mocked(getUserApiRestCatalogue).mockResolvedValue(REST_CATALOGUE)
    vi.mocked(getUserApiMcpCatalogue).mockResolvedValue(MCP_CATALOGUE)
    vi.mocked(listUserApiTokens).mockResolvedValue([])
    vi.mocked(listUserApiActivity).mockResolvedValue(page([]))
  })

  it('shows the REST tokens, the MCP tokens and the activity log when the user may use both', async () => {
    onFor(true, true)
    const { wrapper } = await mountView()

    expect(tabs()).toEqual(['rest', 'mcp', 'activity'])
    expect(text('api-access-tab-rest')).toBe('apiAccess.tabs.rest')
    expect(el('api-tokens-rest')).not.toBeNull()
    expect(listUserApiTokens).toHaveBeenCalledWith('rest')
    wrapper.unmount()
  })

  it('shows the REST base URL with its copy button, without a log under the tokens', async () => {
    onFor(true, true)
    const { wrapper } = await mountView()
    const rest = el('api-tokens-rest')!

    expect(text('api-token-server-url', rest)).toBe('https://panel.test/api')
    expect(el('api-token-server-url-copy', rest)).not.toBeNull()
    expect(el('api-token-docs', rest)).toBeNull()
    expect(el('api-activity', rest)).toBeNull()
    wrapper.unmount()
  })

  it('shows the MCP URL with its copy button on the MCP tab', async () => {
    onFor(true, true)
    const { wrapper } = await mountView('/my-account?tab=api&tokens=mcp')
    const mcp = el('api-tokens-mcp')!

    expect(text('api-token-server-url', mcp)).toBe('https://panel.test/mcp')
    expect(el('api-token-server-url-copy', mcp)).not.toBeNull()
    expect(el('api-token-docs', mcp)).toBeNull()
    wrapper.unmount()
  })

  it('has no MCP tab and asks for no MCP catalogue when only REST is on', async () => {
    onFor(true, false)
    const { wrapper } = await mountView()

    expect(tabs()).toEqual(['rest', 'activity'])
    expect(getUserApiMcpCatalogue).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('has no REST tab when only MCP is on', async () => {
    onFor(false, true)
    const { wrapper } = await mountView()

    expect(tabs()).toEqual(['mcp', 'activity'])
    expect(getUserApiRestCatalogue).not.toHaveBeenCalled()
    expect(el('api-tokens-mcp')).not.toBeNull()
    wrapper.unmount()
  })

  it('says the API is not available when the user may use neither', async () => {
    onFor(false, false)
    const { wrapper } = await mountView()

    expect(tabs()).toEqual([])
    expect(text('api-access-none')).toContain('apiAccess.none.title')
    expect(el('api-tokens-rest')).toBeNull()
    wrapper.unmount()
  })

  it('shows the load error and tries again', async () => {
    vi.mocked(getUserApiStatus)
      .mockRejectedValueOnce({ response: { status: 500, data: { message: 'Broken' } } })
      .mockResolvedValue({ rest: { enabled: true }, mcp: { enabled: false } })
    const { wrapper } = await mountView()

    expect(text('api-access-error')).toContain('Broken')
    expect(el('api-tokens-rest')).toBeNull()

    await click('api-access-retry')
    expect(el('api-tokens-rest')).not.toBeNull()
    wrapper.unmount()
  })

  it('creates a REST token through the user API', async () => {
    onFor(true, false)
    vi.mocked(createUserApiToken).mockResolvedValue({ ...token({ id: 9, name: 'CI' }), plain_text_token: '9|secret' })
    const { wrapper } = await mountView()

    await click('api-token-create', el('api-tokens-rest')!)
    const name = el<HTMLInputElement>('api-token-name')!.querySelector('input')!
    name.value = 'CI'
    name.dispatchEvent(new Event('input'))
    await flushPromises()
    await click('api-token-submit')

    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: null })
    expect(el('api-token-plain')!.querySelector('input')!.value).toContain('9|secret')
    expect(text('api-token-example')).toContain('https://panel.test/api/projects')
    wrapper.unmount()
  })

  it('opens the activity log of the kinds on, a tab each, naming the tokens of the kind', async () => {
    onFor(true, true)
    vi.mocked(listUserApiTokens).mockImplementation(async kind => kind === 'rest' ? [token()] : [])
    vi.mocked(listUserApiActivity).mockResolvedValue(page([call(), call({ id: 2, token_id: 8, token_name: 'Old' })]))
    const { wrapper } = await mountView('/my-account?tab=api&tokens=activity')

    expect(el('api-access-activity-kind-rest')).not.toBeNull()
    expect(el('api-access-activity-kind-mcp')).not.toBeNull()
    expect(listUserApiActivity).toHaveBeenLastCalledWith('rest', { page: 1 })
    expect(text('api-activity-token', el('api-activity-row-1')!)).toBe('Laptop')
    expect(text('api-activity-token', el('api-activity-row-2')!)).toBe('settings.api.activity.deletedToken')

    await click('api-access-activity-kind-mcp')
    expect(listUserApiActivity).toHaveBeenLastCalledWith('mcp', { page: 1 })
    wrapper.unmount()
  })

  it('opens the calls of one token from its row menu on the Activity tab', async () => {
    onFor(true, true)
    vi.mocked(listUserApiTokens).mockImplementation(async kind => [token({ kind })])
    vi.mocked(listUserApiActivity).mockResolvedValue(page([call()]))
    const { wrapper, router } = await mountView()

    await click('api-token-actions', el('api-token-3', el('api-tokens-rest')!)!)
    await click('api-token-activity', el('api-token-menu-3')!)
    await flushPromises()

    expect(listUserApiActivity).toHaveBeenLastCalledWith('rest', { page: 1, token_ids: [3] })
    expect(el('api-access-activity')).not.toBeNull()
    expect(router.currentRoute.value.query).toEqual({ tab: 'api', tokens: 'activity' })
    wrapper.unmount()
  })
})

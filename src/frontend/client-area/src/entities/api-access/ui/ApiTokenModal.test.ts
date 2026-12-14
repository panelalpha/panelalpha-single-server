import type { VueWrapper } from '@vue/test-utils'
import type { ApiAccess } from '@/entities/api-access/api-access.api'
import type { AccessToken, ApiKind, TokenDialogApi } from '@/entities/api-access/token-api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { accessFixture, accessTokenFixture, mcpTokenFixture, tokenFixture } from '@/entities/api-access/api-access.fixtures'
import { CONNECT_AI_TOKEN_DIALOG, userApiTokens } from '@/entities/api-access/token-api'
import { createToken, updateTokenCommands, updateTokenProjects } from '@/entities/mcp/mcp.api'
import { createUserApiToken, listUserApiProjects, updateUserApiTokenPermissions, updateUserApiTokenProjects } from '@/entities/user-api/user-api.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import ApiTokenModal from './ApiTokenModal.vue'

vi.mock('@/entities/user-api/user-api.api', () => ({
  createUserApiToken: vi.fn(),
  listUserApiProjects: vi.fn(),
  updateUserApiTokenPermissions: vi.fn(),
  updateUserApiTokenProjects: vi.fn(),
}))

vi.mock('@/entities/mcp/mcp.api', () => ({
  createToken: vi.fn(),
  updateTokenCommands: vi.fn(),
  updateTokenProjects: vi.fn(),
}))

vi.mock('@/entities/mcp/mcp-url', () => ({ mcpServerUrl: () => 'https://panel.test/mcp' }))

type Exposed = { openCreate: () => void, openEdit: (token: AccessToken) => void }

/** The page's tokens of each kind as Settings, API has them: the user API for REST, Connect AI's `/mcp-tokens` for MCP. */
function dialogApi (kind: ApiKind): TokenDialogApi {
  return kind === 'rest' ? { tokens: userApiTokens('rest'), permissionField: 'permissions', projects: listUserApiProjects } : CONNECT_AI_TOKEN_DIALOG
}

async function mountModal (access: ApiAccess = accessFixture(), kind: ApiKind = 'rest') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(ApiTokenModal, { props: { access, kind, api: dialogApi(kind) }, global: { plugins: [pinia] }, attachTo: document.body })
  return { wrapper, alerts: useAlertsStore() }
}

function el<T extends HTMLElement = HTMLElement> (testid: string): T | null {
  return document.querySelector<T>(`[data-testid="${CSS.escape(testid)}"]`)
}

async function setInput (selector: string, value: string | boolean) {
  const input = document.querySelector<HTMLInputElement>(selector)!
  if (typeof value === 'boolean') {
    if (input.checked !== value) {
      input.click()
    }
  } else {
    input.value = value
    input.dispatchEvent(new Event('input'))
  }
  await flushPromises()
}

async function click (testid: string) {
  el(testid)!.click()
  await flushPromises()
}

async function open (wrapper: VueWrapper, token?: AccessToken) {
  const exposed = wrapper.vm as unknown as Exposed
  if (token) {
    exposed.openEdit(token)
  } else {
    exposed.openCreate()
  }
  await flushPromises()
}

describe('ApiTokenModal keys and closing', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue([])
  })

  it('creates on Enter only with a name, keeps the secret until it is saved, and closes every way', async () => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture({ id: 7, name: 'CI' }), plain_text_token: 'plain-secret' })
    const { wrapper } = await mountModal()
    await open(wrapper)
    const name = () => document.querySelector<HTMLInputElement>('[data-testid="api-token-name"] input')!
    const dialog = () => wrapper.getComponent({ name: 'AppDialog' })

    name().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await flushPromises()
    expect(createUserApiToken).not.toHaveBeenCalled()

    await setInput('[data-testid="api-token-name"] input', 'CI')
    name().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await flushPromises()
    expect(createUserApiToken).toHaveBeenCalledOnce()

    wrapper.getComponent({ name: 'BasicModal' }).vm.$emit('button-click', 'continue')
    await flushPromises()
    expect(dialog().props('modelValue')).toBe(true)

    wrapper.getComponent({ name: 'BasicModal' }).vm.$emit('modal-close')
    await flushPromises()
    expect(dialog().props('modelValue')).toBe(false)
    dialog().vm.$emit('afterLeave')
    await flushPromises()

    await open(wrapper)
    expect(name().value).toBe('')
    dialog().vm.$emit('update:modelValue', false)
    await flushPromises()
    expect(dialog().props('modelValue')).toBe(false)
    wrapper.unmount()
  })
})

describe('ApiTokenModal REST create', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue([])
  })

  it('creates a token with every operation and a 90-day expiry by default', async () => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture({ id: 7, name: 'CI' }), plain_text_token: 'plain-secret' })
    const { wrapper } = await mountModal()
    await open(wrapper)

    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    expect(el('api-token-access-all')!.textContent).toContain('settings.api.rest.everything')
    await setInput('[data-testid="api-token-name"] input', 'CI')
    await click('api-token-submit')

    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: null })
    expect(el('api-token-plain')!.querySelector('input')!.value).toContain('plain-secret')
    expect(el('api-token-url')!.querySelector('input')!.value).toBe('https://panel.test/api')
    expect(el('api-token-example')!.textContent!.trim()).toBe('curl -H "Authorization: Bearer plain-secret" https://panel.test/api/projects')
    expect(wrapper.emitted('created')).toEqual([[accessTokenFixture({ id: 7, name: 'CI' })]])
    expect(el<HTMLButtonElement>('api-token-continue')!.disabled).toBe(true)
    wrapper.unmount()
  })

  it('offers every operation of the Engine\'s catalogue, none picked when the switch goes off, and sends the picked ones', async () => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture({ permissions: ['GET /domains'] }), plain_text_token: 'x' })
    const { wrapper } = await mountModal()
    await open(wrapper)

    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-access-all"] input')!.checked).toBe(true)
    expect(el('api-token-permissions')).toBeNull()
    expect(el('api-token-permissions-info')).toBeNull()
    expect(el('api-token-access-all')!.textContent!.trim()).toBe('settings.api.rest.everything')
    await setInput('[data-testid="api-token-name"] input', 'Domains')
    await setInput('[data-testid="api-token-access-some"] input', true)
    expect(el('api-token-permissions-info')!.textContent!.trim()).toBe('settings.api.rest.pickerInfo')
    expect(document.querySelectorAll('[data-testid^="api-token-permissions-group-"][data-testid$="-level"]').length).toBe(2)
    expect(el('api-token-permissions-group-delete')).not.toBeNull()
    // base#411 note 616782: "Only the operations I choose" starts with nothing picked, so it is never "All" by another name.
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-read-check"] input')!.checked).toBe(false)
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-delete-check"] input')!.checked).toBe(false)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await click('api-token-permissions-group-read-toggle')
    await setInput('[data-testid="api-token-permissions-item-GET /domains"] input', true)
    await click('api-token-submit')

    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'rest', name: 'Domains', permissions: ['GET /domains'], expires_in: '90d', projects: null })
    wrapper.unmount()
  })

  it('cannot create a token with no operation', async () => {
    const { wrapper } = await mountModal()
    await open(wrapper)

    await setInput('[data-testid="api-token-name"] input', 'Nothing')
    await setInput('[data-testid="api-token-access-some"] input', true)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await setInput('[data-testid="api-token-permissions-group-delete-check"] input', true)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(false)
    await setInput('[data-testid="api-token-permissions-group-delete-check"] input', false)

    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    wrapper.unmount()
  })

  it('shows a 422 under its field and keeps the form', async () => {
    vi.mocked(createUserApiToken).mockRejectedValue({ response: { status: 422, data: { errors: { name: ['Taken.'], permissions: ['Unknown operation.'] } } } })
    const { wrapper } = await mountModal()
    await open(wrapper)

    await setInput('[data-testid="api-token-name"] input', 'CI')
    await click('api-token-submit')

    expect(el('api-token-name')!.textContent).toContain('Taken.')
    expect(el('api-token-error')!.textContent).toContain('Unknown operation.')
    expect(el('api-token-plain')).toBeNull()
    wrapper.unmount()
  })

  it('says the Engine cannot list its operations and sends null', async () => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture(), plain_text_token: 'x' })
    const { wrapper } = await mountModal(accessFixture({ rest: { catalog_available: false }, catalog: { mcp: [], rest: [] } }))
    await open(wrapper)

    expect(el('api-token-no-catalog')!.textContent).toContain('settings.api.noCatalog')
    expect(el('api-token-access')).toBeNull()
    await setInput('[data-testid="api-token-name"] input', 'CI')
    await click('api-token-submit')

    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: null })
    wrapper.unmount()
  })
})

describe('ApiTokenModal REST edit', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue([])
  })

  it('starts from the token\'s operations and saves a change', async () => {
    const token = accessTokenFixture({ id: 3, permissions: ['GET /projects'] })
    vi.mocked(updateUserApiTokenPermissions).mockResolvedValue(tokenFixture({ id: 3, permissions: null }))
    const { wrapper, alerts } = await mountModal()
    const addAlert = vi.spyOn(alerts, 'addAlert')
    await open(wrapper, token)

    expect(el('api-token-name')).toBeNull()
    expect(el('api-token-permissions-search')).not.toBeNull()
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await setInput('[data-testid="api-token-access-all"] input', true)
    await click('api-token-submit')

    expect(updateUserApiTokenPermissions).toHaveBeenCalledExactlyOnceWith(3, null)
    expect(wrapper.emitted('updated')).toEqual([[{ ...token, permissions: null }]])
    expect(addAlert).toHaveBeenCalledWith({ success: true, successMessage: 'settings.api.tokens.updated' })
    wrapper.unmount()
  })

  it('starts a token that has every operation with none picked when it switches to its own list', async () => {
    const token = accessTokenFixture({ id: 4, permissions: null })
    vi.mocked(updateUserApiTokenPermissions).mockResolvedValue(tokenFixture({ id: 4, permissions: ['GET /domains'] }))
    const { wrapper } = await mountModal()
    await open(wrapper, token)

    await setInput('[data-testid="api-token-access-some"] input', true)
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-read-check"] input')!.checked).toBe(false)
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-delete-check"] input')!.checked).toBe(false)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await click('api-token-permissions-group-read-toggle')
    await setInput('[data-testid="api-token-permissions-item-GET /domains"] input', true)
    await click('api-token-submit')

    expect(updateUserApiTokenPermissions).toHaveBeenCalledExactlyOnceWith(4, ['GET /domains'])
    wrapper.unmount()
  })
})

describe('ApiTokenModal MCP', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue([])
  })

  it('creates an MCP token in the same dialog: name, expiry, every project command of the catalogue, then claude mcp add', async () => {
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture({ id: 8, name: 'Laptop' }), plain_text_token: 'mcp-secret' })
    const { wrapper } = await mountModal(accessFixture(), 'mcp')
    await open(wrapper)

    expect(el('api-token-modal')!.textContent).toContain('settings.api.mcp.createTitle')
    expect(el('api-token-expiry')).not.toBeNull()
    await setInput('[data-testid="api-token-name"] input', 'Laptop')
    await setInput('[data-testid="api-token-access-some"] input', true)
    expect(el('api-token-permissions-info')!.textContent!.trim()).toBe('settings.api.mcp.pickerInfo')
    expect(document.querySelectorAll('[data-testid^="api-token-permissions-group-"][data-testid$="-level"]').length).toBe(2)
    expect(el('api-token-permissions-row-server_info')).toBeNull()
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-read-check"] input')!.checked).toBe(false)
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-delete-check"] input')!.checked).toBe(false)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await setInput('[data-testid="api-token-permissions-group-read-check"] input', true)
    await click('api-token-submit')

    expect(createToken).toHaveBeenCalledExactlyOnceWith('Laptop', ['project_list'], '90d', null)
    expect(el('api-token-plain')!.querySelector('input')!.value).toContain('mcp-secret')
    expect(el('api-token-url')!.querySelector('input')!.value).toBe('https://panel.test/mcp')
    expect(el('api-token-example')!.textContent!.trim()).toBe('claude mcp add --transport http panelalpha https://panel.test/mcp --header "Authorization: Bearer mcp-secret"')
    expect(el('api-token-example-copy')).not.toBeNull()
    expect(wrapper.emitted('created')).toEqual([[accessTokenFixture({ id: 8, name: 'Laptop' })]])
    wrapper.unmount()
  })

  it('shows a 422 on commands under the commands', async () => {
    vi.mocked(createToken).mockRejectedValue({ response: { status: 422, data: { errors: { commands: ['Nothing left.'] } } } })
    const { wrapper } = await mountModal(accessFixture(), 'mcp')
    await open(wrapper)

    await setInput('[data-testid="api-token-name"] input', 'CI')
    await click('api-token-submit')

    expect(el('api-token-error')!.textContent).toContain('Nothing left.')
    wrapper.unmount()
  })

  it('changes the commands of an MCP token with PUT /mcp-tokens/{id}/commands', async () => {
    const token = accessTokenFixture({ id: 7, name: 'Cursor', permissions: ['project_list'] })
    vi.mocked(updateTokenCommands).mockResolvedValue(mcpTokenFixture({ commands: ['project_list', 'project_delete'] }))
    const { wrapper } = await mountModal(accessFixture(), 'mcp')
    await open(wrapper, token)

    expect(el('api-token-edit-name')!.textContent!.trim()).toBe('settings.api.mcp.editFor')
    await setInput('[data-testid="api-token-access-some"] input', true)
    await setInput('[data-testid="api-token-permissions-group-delete-check"] input', true)
    await click('api-token-submit')

    expect(updateTokenCommands).toHaveBeenCalledExactlyOnceWith(7, ['project_list', 'project_delete'], undefined)
    expect(wrapper.emitted('updated')).toEqual([[accessTokenFixture({ id: 7, name: 'Cursor', permissions: ['project_list', 'project_delete'] })]])
    wrapper.unmount()
  })

  it('changes the commands of the MCP token on its own Engine (two Engines may number a token alike)', async () => {
    const token = accessTokenFixture({ id: 7, engine_id: 2, name: 'Cursor', permissions: ['project_list'] })
    vi.mocked(updateTokenCommands).mockResolvedValue(mcpTokenFixture({ engine_id: 2, commands: ['project_list', 'project_delete'] }))
    const { wrapper } = await mountModal(accessFixture(), 'mcp')
    await open(wrapper, token)

    await setInput('[data-testid="api-token-access-some"] input', true)
    await setInput('[data-testid="api-token-permissions-group-delete-check"] input', true)
    await click('api-token-submit')

    expect(updateTokenCommands).toHaveBeenCalledExactlyOnceWith(7, ['project_list', 'project_delete'], 2)
    expect(wrapper.emitted('updated')).toEqual([[accessTokenFixture({ id: 7, engine_id: 2, name: 'Cursor', permissions: ['project_list', 'project_delete'] })]])
    wrapper.unmount()
  })
})

describe('ApiTokenModal projects', () => {
  const SITES = [
    { username: 'shop', name: 'Shop', domain: 'shop.example.com' },
    { username: 'blog', name: null, domain: null },
  ]

  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue(SITES)
  })

  /** The create calls of the kind's token route: the user API for REST, Connect AI's `/mcp-tokens` for MCP (Community). */
  function sent (kind: ApiKind): unknown[][] {
    return kind === 'rest' ? vi.mocked(createUserApiToken).mock.calls : vi.mocked(createToken).mock.calls
  }

  async function chooseScope (value: 'all' | 'some') {
    await setInput(`[data-testid="api-token-projects-${value}"] input`, true)
  }

  it.each(['rest', 'mcp'] as const)('offers "All projects" by default in the %s dialog and sends no limit', async kind => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture({ id: 7, name: 'CI' }), plain_text_token: 'x' })
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture({ id: 8, name: 'CI' }), plain_text_token: 'x' })
    const { wrapper } = await mountModal(accessFixture(), kind)
    await open(wrapper)

    expect(listUserApiProjects).toHaveBeenCalledOnce()
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-projects-all"] input')!.checked).toBe(true)
    expect(el('api-token-projects-all')!.textContent).toContain('settings.api.tokens.projectsAll')
    expect(el('api-token-projects')).toBeNull()
    await setInput('[data-testid="api-token-name"] input', 'CI')
    await click('api-token-submit')

    expect(sent(kind)).toEqual(kind === 'rest'
      ? [[{ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: null }]]
      : [['CI', undefined, '90d', null]])
    wrapper.unmount()
  })

  it.each(['rest', 'mcp'] as const)('limits a %s token to the projects picked, and needs at least one', async kind => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture({ id: 7, name: 'CI', projects: ['blog'] }), plain_text_token: 'x' })
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture({ id: 8, name: 'CI', projects: ['blog'] }), plain_text_token: 'x' })
    const { wrapper } = await mountModal(accessFixture(), kind)
    await open(wrapper)
    await setInput('[data-testid="api-token-name"] input', 'CI')

    await chooseScope('some')
    expect(el('api-token-projects')!.textContent).toContain('shop.example.com')
    expect(el('api-token-project-shop-name')!.textContent!.trim()).toBe('Shop')
    expect(el('api-token-project-blog-name')!.textContent!.trim()).toBe('blog')
    expect(el('api-token-projects-pick')!.textContent).toContain('settings.api.tokens.projectsPick')
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await setInput('[data-testid="api-token-project-shop"] input', true)
    await setInput('[data-testid="api-token-project-blog"] input', true)
    await setInput('[data-testid="api-token-project-shop"] input', false)
    expect(el('api-token-projects-pick')).toBeNull()
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(false)
    await click('api-token-submit')

    expect(sent(kind)).toEqual(kind === 'rest'
      ? [[{ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: ['blog'] }]]
      : [['CI', undefined, '90d', ['blog']]])
    expect(wrapper.emitted('created')![0]![0]).toMatchObject({ projects: ['blog'] })
    wrapper.unmount()
  })

  it('going back to "All projects" sends no limit, and a 422 on projects shows under the field', async () => {
    vi.mocked(createUserApiToken).mockRejectedValue({ response: { status: 422, data: { errors: { projects: ['You have no such project: blog.'] } } } })
    const { wrapper } = await mountModal()
    await open(wrapper)
    await setInput('[data-testid="api-token-name"] input', 'CI')
    await chooseScope('some')
    await setInput('[data-testid="api-token-project-blog"] input', true)
    await chooseScope('all')
    await click('api-token-submit')

    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: null })
    expect(el('api-token-projects-error')!.textContent).toContain('You have no such project: blog.')
    wrapper.unmount()
  })

  it('says when there is no project to choose, and a new dialog starts again from "All projects"', async () => {
    vi.mocked(listUserApiProjects).mockResolvedValue([])
    const { wrapper } = await mountModal()
    await open(wrapper)
    await chooseScope('some')

    expect(el('api-token-projects-none')!.textContent).toContain('settings.api.tokens.projectsNone')
    wrapper.getComponent({ name: 'BasicModal' }).vm.$emit('modal-close')
    await flushPromises()
    await open(wrapper)
    expect(el('api-token-projects')).toBeNull()
    wrapper.unmount()
  })
})

describe('ApiTokenModal permissions choice', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue([])
  })

  it.each(['rest', 'mcp'] as const)('offers all, read only and a chosen list in the %s dialog; read only sends the read items', async kind => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...tokenFixture(), plain_text_token: 'x' })
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture(), plain_text_token: 'x' })
    const { wrapper } = await mountModal(accessFixture(), kind)
    await open(wrapper)

    expect(el('api-token-access-read')!.textContent).toContain(`settings.api.${kind}.readOnly`)
    expect(el('api-token-access-some')!.textContent).toContain(`settings.api.${kind}.chosen`)
    expect(el('api-token-permissions')).toBeNull()
    await setInput('[data-testid="api-token-name"] input', 'CI')
    await setInput('[data-testid="api-token-access-read"] input', true)
    expect(el('api-token-permissions')).toBeNull()
    await click('api-token-submit')

    expect(kind === 'rest' ? vi.mocked(createUserApiToken).mock.calls : vi.mocked(createToken).mock.calls).toEqual(kind === 'rest'
      ? [[{ kind: 'rest', name: 'CI', permissions: ['GET /projects', 'GET /domains'], expires_in: '90d', projects: null }]]
      : [['CI', ['project_list'], '90d', null]])
    wrapper.unmount()
  })

  it('opens a token of only the read items on read only, and one of its own list on the chosen list', async () => {
    const { wrapper } = await mountModal()
    await open(wrapper, accessTokenFixture({ id: 3, permissions: ['GET /domains', 'GET /projects'] }))
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-access-read"] input')!.checked).toBe(true)
    wrapper.getComponent({ name: 'BasicModal' }).vm.$emit('modal-close')
    await flushPromises()

    await open(wrapper, accessTokenFixture({ id: 4, permissions: ['GET /domains'] }))
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-access-some"] input')!.checked).toBe(true)
    expect(document.querySelector<HTMLInputElement>('[data-testid="api-token-permissions-group-read-check"] input')!.checked).toBe(false)
    wrapper.unmount()
  })
})

describe('ApiTokenModal edit projects', () => {
  const SITES = [
    { username: 'shop', name: 'Shop', domain: 'shop.example.com' },
    { username: 'blog', name: null, domain: null },
  ]

  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listUserApiProjects).mockResolvedValue(SITES)
  })

  function checked (testid: string): boolean {
    return document.querySelector<HTMLInputElement>(`[data-testid="${CSS.escape(testid)}"] input`)!.checked
  }

  it('opens a REST token on its own projects and saves only the projects with PUT /user-api/tokens/{id}/projects', async () => {
    const token = accessTokenFixture({ id: 3, permissions: ['GET /projects'], projects: ['shop'] })
    vi.mocked(updateUserApiTokenProjects).mockResolvedValue(tokenFixture({ id: 3, permissions: ['GET /projects'], projects: ['shop', 'blog'] }))
    const { wrapper } = await mountModal()
    await open(wrapper, token)

    expect(listUserApiProjects).toHaveBeenCalledOnce()
    expect(checked('api-token-projects-some')).toBe(true)
    expect(checked('api-token-project-shop')).toBe(true)
    expect(checked('api-token-project-blog')).toBe(false)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await setInput('[data-testid="api-token-project-blog"] input', true)
    await click('api-token-submit')

    expect(updateUserApiTokenProjects).toHaveBeenCalledExactlyOnceWith(3, ['shop', 'blog'])
    expect(updateUserApiTokenPermissions).not.toHaveBeenCalled()
    expect(wrapper.emitted('updated')).toEqual([[{ ...token, projects: ['shop', 'blog'] }]])
    wrapper.unmount()
  })

  it('limits an MCP token of every project to one with PUT /mcp-tokens/{id}/projects, and "All projects" sends null', async () => {
    const token = accessTokenFixture({ id: 7, name: 'Cursor' })
    vi.mocked(updateTokenProjects).mockResolvedValue(mcpTokenFixture({ projects: ['blog'] }))
    const { wrapper } = await mountModal(accessFixture(), 'mcp')
    await open(wrapper, token)

    expect(checked('api-token-projects-all')).toBe(true)
    await setInput('[data-testid="api-token-projects-some"] input', true)
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await setInput('[data-testid="api-token-project-blog"] input', true)
    await click('api-token-submit')
    expect(updateTokenProjects).toHaveBeenCalledExactlyOnceWith(7, ['blog'], undefined)
    expect(updateTokenCommands).not.toHaveBeenCalled()

    vi.mocked(updateTokenProjects).mockResolvedValue(mcpTokenFixture({ projects: null }))
    await open(wrapper, accessTokenFixture({ id: 7, name: 'Cursor', projects: ['blog'] }))
    await setInput('[data-testid="api-token-projects-all"] input', true)
    await click('api-token-submit')
    expect(updateTokenProjects).toHaveBeenLastCalledWith(7, null, undefined)
    expect(wrapper.emitted('updated')).toEqual([[accessTokenFixture({ id: 7, name: 'Cursor', projects: ['blog'] })], [accessTokenFixture({ id: 7, name: 'Cursor' })]])
    wrapper.unmount()
  })

  it('saves the permissions and the projects when both changed; a refused projects change keeps the dialog open on its error', async () => {
    const token = accessTokenFixture({ id: 3, permissions: ['GET /projects'] })
    vi.mocked(updateUserApiTokenPermissions).mockResolvedValue(tokenFixture({ id: 3, permissions: null }))
    vi.mocked(updateUserApiTokenProjects).mockRejectedValue({ response: { status: 422, data: { errors: { projects: ['You have no such project: shop.'] } } } })
    const { wrapper } = await mountModal()
    await open(wrapper, token)

    await setInput('[data-testid="api-token-access-all"] input', true)
    await setInput('[data-testid="api-token-projects-some"] input', true)
    await setInput('[data-testid="api-token-project-shop"] input', true)
    await click('api-token-submit')

    expect(updateUserApiTokenPermissions).toHaveBeenCalledExactlyOnceWith(3, null)
    expect(updateUserApiTokenProjects).toHaveBeenCalledExactlyOnceWith(3, ['shop'])
    expect(el('api-token-projects-error')!.textContent).toContain('You have no such project: shop.')
    expect(el('api-token-modal')).not.toBeNull()
    expect(wrapper.emitted('updated')).toEqual([[{ ...token, permissions: null }]])

    vi.mocked(updateUserApiTokenProjects).mockResolvedValue(tokenFixture({ id: 3, permissions: null, projects: ['shop'] }))
    await click('api-token-submit')
    expect(updateUserApiTokenPermissions).toHaveBeenCalledOnce()
    expect(wrapper.emitted('updated')![1]).toEqual([{ ...token, permissions: null, projects: ['shop'] }])
    wrapper.unmount()
  })

  it.each([
    ['an Engine token made before', { engine_id: 2 }, 'settings.api.tokens.projectsFixedEarlier'],
    ['an AI app\'s OAuth key', { oauth: true }, 'settings.api.tokens.projectsFixedOAuth'],
  ] as const)('keeps the projects of %s and still changes its commands', async (_name, fields, text) => {
    const token = accessTokenFixture({ id: 7, name: 'Cursor', permissions: ['project_list'], projects: ['shop'], ...fields })
    vi.mocked(updateTokenCommands).mockResolvedValue(mcpTokenFixture({ commands: null, projects: ['shop'], ...fields }))
    const { wrapper } = await mountModal(accessFixture(), 'mcp')
    await open(wrapper, token)

    expect(el('api-token-projects-fixed')!.textContent!.trim()).toBe(text)
    expect(el('api-token-project-scope')).toBeNull()
    expect(listUserApiProjects).not.toHaveBeenCalled()
    await setInput('[data-testid="api-token-access-all"] input', true)
    await click('api-token-submit')

    expect(updateTokenCommands).toHaveBeenCalledExactlyOnceWith(7, null, token.engine_id)
    expect(updateTokenProjects).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps the commands of an MCP token when the catalogue could not be read, and changes its projects', async () => {
    const token = accessTokenFixture({ id: 7, name: 'Cursor', permissions: ['project_list'] })
    vi.mocked(updateTokenProjects).mockResolvedValue(mcpTokenFixture({ commands: ['project_list'], projects: ['shop'] }))
    const { wrapper } = await mountModal(accessFixture({ catalog: { mcp: [], rest: accessFixture().catalog.rest } }), 'mcp')
    await open(wrapper, token)

    expect(el('api-token-no-catalog')!.textContent!.trim()).toBe('settings.api.mcp.noCatalog')
    await setInput('[data-testid="api-token-projects-some"] input', true)
    await setInput('[data-testid="api-token-project-shop"] input', true)
    await click('api-token-submit')

    expect(updateTokenProjects).toHaveBeenCalledExactlyOnceWith(7, ['shop'], undefined)
    expect(updateTokenCommands).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})

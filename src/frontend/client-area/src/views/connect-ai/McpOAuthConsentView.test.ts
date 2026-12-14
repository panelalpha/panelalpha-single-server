import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { routes } from '@/app/router'
import { getOAuthAuthorization, type McpOAuthAuthorization, saveOAuthChoice } from '@/entities/mcp/mcp.api'
import { mountKit } from '@/test/mount-kit'
import McpOAuthConsentView from './McpOAuthConsentView.vue'

vi.mock('@/entities/mcp/mcp.api', () => ({
  getOAuthAuthorization: vi.fn(),
  saveOAuthChoice: vi.fn(),
}))

const request: McpOAuthAuthorization = {
  client_name: 'Claude',
  redirect_uri: 'https://claude.ai/api/mcp/auth_callback',
  redirect_host: 'claude.ai',
  scopes: ['mcp:use'],
  auth_token: 'auth-token',
  csrf_token: 'csrf-token',
  projects: [
    { username: 'shop', name: 'Shop', domain: 'shop.example.com' },
    { username: 'blog', name: null, domain: null },
  ],
  permissions: {
    access: ['full', 'no_delete', 'read'],
    areas: [
      { key: 'projects', tools: { full: 10, no_delete: 8, read: 4 } },
      { key: 'wordpress', tools: { full: 3, no_delete: 3, read: 0 } },
    ],
  },
  chosen: { projects: null, access: 'full', areas: ['projects', 'wordpress'] },
}

async function mountView (path: string) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(path)
  await router.isReady()
  const wrapper = await mountKit(McpOAuthConsentView, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return wrapper
}

describe('McpOAuthConsentView', () => {
  const assign = vi.fn()
  let submit: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(saveOAuthChoice).mockResolvedValue(undefined)
    vi.stubGlobal('location', { ...window.location, assign })
    submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    submit.mockRestore()
    for (const form of document.body.querySelectorAll('form')) {
      form.remove()
    }
  })

  it('shows the client and where it goes back to', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue(request)
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.get('[data-testid="auth-title"]').text()).toBe('heading.connectAi.authorize.title')
    expect(wrapper.find('[data-testid="mcp-oauth-client"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="mcp-oauth-redirect"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="mcp-oauth-approve"]').text()).toBe('button.connectAi.approve')
    expect(wrapper.get('[data-testid="mcp-oauth-deny"]').text()).toBe('button.connectAi.deny')
    wrapper.unmount()
  })

  it('says MCP is turned off and offers only Deny while it is off', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue({ ...request, permissions: null, commands: null, mcp_enabled: false })
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.get('[data-testid="mcp-oauth-mcp-off"]').text()).toBe('heading.connectAi.authorize.mcpOff')
    expect(wrapper.find('[data-testid="mcp-oauth-projects"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mcp-oauth-approve"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mcp-oauth-deny"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows the form as before when MCP is on', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue({ ...request, mcp_enabled: true })
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.find('[data-testid="mcp-oauth-mcp-off"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mcp-oauth-approve"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('approves with Passport\'s form', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue(request)
    const wrapper = await mountView('/connect-ai/authorize')

    await wrapper.get('[data-testid="mcp-oauth-approve"]').trigger('click')
    await flushPromises()

    expect(saveOAuthChoice).toHaveBeenCalledExactlyOnceWith('auth-token', { projects: null, access: 'full', areas: ['projects', 'wordpress'] })
    const form = document.body.querySelector('form')
    expect(form?.getAttribute('action')).toBe('/oauth/authorize')
    expect(form?.querySelector<HTMLInputElement>('input[name="auth_token"]')?.value).toBe('auth-token')
    expect(form?.querySelector('input[name="_method"]')).toBeNull()
    expect(submit).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('denies with a spoofed DELETE', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue(request)
    const wrapper = await mountView('/connect-ai/authorize')

    await wrapper.get('[data-testid="mcp-oauth-deny"]').trigger('click')
    await flushPromises()

    expect(document.body.querySelector<HTMLInputElement>('form input[name="_method"]')?.value).toBe('DELETE')
    expect(submit).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('limits the connection to the projects, access and areas picked', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue(request)
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.find('[data-testid="mcp-oauth-project-shop"]').exists()).toBe(false)
    await wrapper.get('[data-testid="mcp-oauth-projects-some"] input').setValue(true)
    await wrapper.get('[data-testid="mcp-oauth-project-blog"] input').setValue(false)
    await wrapper.get('[data-testid="mcp-oauth-area-wordpress"] input').setValue(false)
    await wrapper.get('[data-testid="mcp-oauth-access-read"] input').setValue(true)
    expect(wrapper.get('[data-testid="mcp-oauth-tool-count"]').text()).toBe('heading.connectAi.authorize.toolCount')

    await wrapper.get('[data-testid="mcp-oauth-approve"]').trigger('click')
    await flushPromises()

    expect(saveOAuthChoice).toHaveBeenCalledExactlyOnceWith('auth-token', { projects: ['shop'], access: 'read', areas: ['projects'] })
    expect(submit).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('cannot approve a choice that leaves nothing', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue(request)
    const wrapper = await mountView('/connect-ai/authorize')

    await wrapper.get('[data-testid="mcp-oauth-area-projects"] input').setValue(false)
    await wrapper.get('[data-testid="mcp-oauth-area-wordpress"] input').setValue(false)

    expect(wrapper.get('[data-testid="mcp-oauth-tool-count"]').text()).toBe('heading.connectAi.authorize.nothingLeft')
    expect(wrapper.get('[data-testid="mcp-oauth-approve"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('stays on the page with the choice when it cannot be kept', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue(request)
    vi.mocked(saveOAuthChoice).mockRejectedValue(new Error('503'))
    const wrapper = await mountView('/connect-ai/authorize')

    await wrapper.get('[data-testid="mcp-oauth-access-read"] input').setValue(true)
    await wrapper.get('[data-testid="mcp-oauth-approve"]').trigger('click')
    await flushPromises()

    expect(submit).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="mcp-oauth-failed"]').text()).toBe('heading.connectAi.authorize.saveFailed')
    expect(wrapper.get<HTMLInputElement>('[data-testid="mcp-oauth-access-read"] input').element.checked).toBe(true)
    wrapper.unmount()
  })

  it('hides an area the panel\'s allowed methods leave without a tool', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue({
      ...request,
      permissions: { ...request.permissions!, areas: [...request.permissions!.areas, { key: 'backups', tools: { full: 0, no_delete: 0, read: 0 } }] },
    })
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.find('[data-testid="mcp-oauth-area-backups"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="mcp-oauth-pick-commands"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('narrows the connection to single commands within the areas and access picked', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue({
      ...request,
      commands: [
        { name: 'project_list', toolset: 'projects', access: 'read', deletes: false, project_scoped: true, area: 'projects' },
        { name: 'project_delete', toolset: 'projects', access: 'write', deletes: true, project_scoped: true, area: 'projects' },
        { name: 'wp_plugin_install', toolset: 'wpcli', access: 'write', deletes: false, project_scoped: true, area: 'wordpress' },
      ],
    })
    const wrapper = await mountView('/connect-ai/authorize')

    await wrapper.get('[data-testid="mcp-oauth-access-no_delete"] input').setValue(true)
    await wrapper.get('[data-testid="mcp-oauth-pick-commands"] input').setValue(true)
    expect(wrapper.findAll('.risk-group').map(group => group.attributes('data-testid'))).toEqual(['mcp-oauth-commands-group-read', 'mcp-oauth-commands-group-create'])
    expect(wrapper.get('[data-testid="mcp-oauth-commands-total"]').text()).toBe('2')
    await wrapper.get('[data-testid="mcp-oauth-commands-group-create-switch"] input').setValue(false)

    await wrapper.get('[data-testid="mcp-oauth-approve"]').trigger('click')
    await flushPromises()

    expect(saveOAuthChoice).toHaveBeenCalledExactlyOnceWith('auth-token', { projects: null, access: 'no_delete', areas: ['projects', 'wordpress'], commands: ['project_list'] })
    wrapper.unmount()
  })

  it('offers projects only on an Engine without the tool choice', async () => {
    vi.mocked(getOAuthAuthorization).mockResolvedValue({ ...request, permissions: null, chosen: { projects: null, access: 'full', areas: null } })
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.find('[data-testid="mcp-oauth-permissions"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="mcp-oauth-no-tool-choice"]').text()).toBe('heading.connectAi.authorize.noToolChoice')
    await wrapper.get('[data-testid="mcp-oauth-approve"]').trigger('click')
    await flushPromises()

    expect(saveOAuthChoice).toHaveBeenCalledExactlyOnceWith('auth-token', { projects: null, access: 'full', areas: null })
    wrapper.unmount()
  })

  it('resumes the authorize URL after sign-in', async () => {
    const wrapper = await mountView('/connect-ai/authorize?resume=%2Foauth%2Fauthorize%3Fclient_id%3Dc')

    expect(assign).toHaveBeenCalledExactlyOnceWith('/oauth/authorize?client_id=c')
    expect(getOAuthAuthorization).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('shows the invalid card when there is no request', async () => {
    vi.mocked(getOAuthAuthorization).mockRejectedValue(new Error('404'))
    const wrapper = await mountView('/connect-ai/authorize')

    expect(wrapper.get('[data-testid="mcp-oauth-invalid"]').text()).toBe('heading.connectAi.authorize.invalid')
    expect(wrapper.get('[data-testid="mcp-oauth-back"]').attributes('href')).toBe('/connect-ai')
    expect(wrapper.find('[data-testid="mcp-oauth-approve"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

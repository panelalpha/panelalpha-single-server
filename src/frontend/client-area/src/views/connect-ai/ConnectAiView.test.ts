import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { getTokenCommandChoice } from '@/entities/api-access/api-access.api'
import { accessFixture, mcpTokenFixture } from '@/entities/api-access/api-access.fixtures'
import { claudeConnectorUrl } from '@/entities/mcp/connect-ai-tools'
import { mcpServerUrl } from '@/entities/mcp/mcp-url'
import { createToken, deleteToken, listTokenActivity, listTokens, revokeToken } from '@/entities/mcp/mcp.api'
import { getUserApiMcpCatalogue, listUserApiProjects } from '@/entities/user-api/user-api.api'
// Frame of the Connect AI screen: written on the hand-made frame, kept green on `PageFrame`.
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import ConnectAiView from './ConnectAiView.vue'

vi.mock('@/entities/mcp/mcp.api', () => ({
  listTokens: vi.fn(),
  createToken: vi.fn(),
  revokeToken: vi.fn(),
  deleteToken: vi.fn(),
  listTokenActivity: vi.fn(),
}))

vi.mock('@/entities/api-access/api-access.api', () => ({
  getTokenCommandChoice: vi.fn(() => new Promise(() => {})),
}))

vi.mock('@/entities/user-api/user-api.api', () => ({
  getUserApiMcpCatalogue: vi.fn(() => new Promise(() => {})),
  listUserApiProjects: vi.fn(),
}))

const width = window.innerWidth

// `false`: a panel whose `connect_ai` offers neither One-click connect nor the command choice (`{ oauth: false, commands: false }`),
// so the page's token-only way stays covered; every edition's server sends both with MCP on (`paidWithMcp`).
async function mountView (communityPanel = false, paidWithMcp = false) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const app = communityPanel
    ? editionApp('single-server-community')
    : editionApp('single-server-pro', paidWithMcp ? {} : { connect_ai: { oauth: false, commands: false } })
  useSessionStore().home = { app: { ...app, community_panel: communityPanel } } as never
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/connect-ai', name: 'connect-ai', component: { render: () => null } },
      { path: '/my-account', name: 'my-account', component: { render: () => null } },
    ],
  })
  await router.push('/connect-ai')
  await router.isReady()
  const wrapper = await mountKit(ConnectAiView, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return wrapper
}

type Mounted = Awaited<ReturnType<typeof mountView>>

/** A tile of the picker (its radio-like input fires `change`). */
async function pickTile (wrapper: Mounted, group: string): Promise<void> {
  await wrapper.get(`[data-testid="ai-tile-${group}"] input`).trigger('change')
  await flushPromises()
}

async function pickVariant (wrapper: Mounted, tool: string): Promise<void> {
  await wrapper.get(`[data-testid="tool-variant-${tool}"]`).trigger('click')
  await flushPromises()
}

async function click (wrapper: Mounted, testid: string): Promise<void> {
  await wrapper.get(`[data-testid="${testid}"]`).trigger('click')
  await flushPromises()
}

/** The well a code element sits in, as the copy icon beside it. */
function wellOf (code: ReturnType<Awaited<ReturnType<typeof mountView>>['get']>): HTMLElement {
  return code.element.parentElement!
}

describe('ConnectAiView frame', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    // The sidebar list (and the 48px content padding) start at 1200px.
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('renders the title, the divider, the sidebar list and the Claude Code panel in the content column', async () => {
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="connect-ai-title"]').text()).toBe('heading.connectAi.title')
    expect(wrapper.find('.v-divider').exists()).toBe(true)
    expect(wrapper.find('[data-testid="connect-ai-sidebar"]').exists()).toBe(true)
    expect(wrapper.get('.v-col--cols-lg-10').classes()).toContain('pl-12')
    expect(wrapper.get('.v-col--cols-lg-10').find('[data-testid="connect-ai-panel-title"]').exists()).toBe(true)
    expect(listTokens).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('switches the content column to the tokens view from the sidebar', async () => {
    const wrapper = await mountView()

    await wrapper.get('[data-testid="connect-ai-sidebar-tokens"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="connect-ai-panel-title"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="connect-ai-server-url-title"]').text()).toBe('heading.connectAi.serverUrl')
    expect(wrapper.get('[data-testid="connect-ai-tokens-title"]').text()).toBe('heading.connectAi.tokens')
    wrapper.unmount()
  })
})

describe('ConnectAiView tile picker', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('starts on Claude with the One click tag and the connector link when OAuth is on', async () => {
    const wrapper = await mountView(true)

    expect(wrapper.get('[data-testid="connect-ai-pick-title"]').text()).toBe('Choose Your AI Tool')
    expect(wrapper.get<HTMLInputElement>('[data-testid="ai-tile-claude"] input').element.checked).toBe(true)
    expect(wrapper.findAll('.ai-tiles__tag')).toHaveLength(1)
    expect(wrapper.find('[data-testid="connect-ai-oauth-url"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="connect-ai-connect-link"]').attributes('href'))
      .toBe(claudeConnectorUrl(mcpServerUrl()))
    wrapper.unmount()
  })

  it('starts on Claude Code without a tag or a connect link when OAuth is off', async () => {
    const wrapper = await mountView(false)

    expect(wrapper.get<HTMLInputElement>('[data-testid="ai-tile-claude"] input').element.checked).toBe(true)
    expect(wrapper.find('.ai-tiles__tag').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-connect-link"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-oauth"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-quick"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="connect-ai-create-token"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="tool-variant-claudecode"]').attributes('aria-pressed')).toBe('true')
    wrapper.unmount()
  })

  it('shows the Cursor panel after a click on its tile, without scrolling', async () => {
    const wrapper = await mountView(true)

    await pickTile(wrapper, 'cursor')

    expect(wrapper.get<HTMLInputElement>('[data-testid="ai-tile-cursor"] input').element.checked).toBe(true)
    expect(wrapper.find('[data-testid="tool-variant-claude"]').exists()).toBe(false)
    expect(window.scrollTo).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('shows the Codex steps on its tab while the ChatGPT tile stays checked', async () => {
    const wrapper = await mountView(true)

    await pickTile(wrapper, 'chatgpt')
    await pickVariant(wrapper, 'codex')

    expect(wrapper.get<HTMLInputElement>('[data-testid="ai-tile-chatgpt"] input').element.checked).toBe(true)
    expect(wrapper.get('[data-testid="tool-variant-codex"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.get('[data-testid="connect-ai-oauth-code"]').text()).toContain('codex mcp add panelalpha')
    wrapper.unmount()
  })

  it('hides the tiles on the Manage views and brings them back from the sidebar entry', async () => {
    const wrapper = await mountView(true)

    await click(wrapper, 'connect-ai-sidebar-tokens')
    expect(wrapper.find('[data-testid="connect-ai-pick-title"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-tile-claude"]').exists()).toBe(false)

    await click(wrapper, 'connect-ai-sidebar-claude')
    expect(wrapper.find('[data-testid="ai-tile-claude"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="connect-ai-sidebar-claude"]').classes()).toContain('v-list-item--active')
    wrapper.unmount()
  })
})

describe('ConnectAiView One-click connect', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('stays "Coming soon" without One-click connect, with the token steps shown', async () => {
    const wrapper = await mountView(false)

    expect(wrapper.get('[data-testid="connect-ai-quick"]').text()).toContain('general.comingSoon')
    expect(wrapper.get('[data-testid="connect-ai-quick"]').text()).toContain('heading.connectAi.oneClickConnect.subtitle')
    expect(wrapper.find('[data-testid="connect-ai-oauth"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-manual-toggle"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-create-token"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('connects with OAuth on a paid panel too when MCP is on for the client', async () => {
    const wrapper = await mountView(false, true)

    await pickVariant(wrapper, 'claudecode')
    expect(wrapper.get('[data-testid="connect-ai-oauth"]').get('[data-testid="connect-ai-oauth-code"]').text()).toContain('claude mcp add --transport http panelalpha')
    expect(wrapper.find('[data-testid="connect-ai-quick"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('connects with OAuth on the Community panel, with no One-click header and the token steps folded', async () => {
    const wrapper = await mountView(true)

    await pickVariant(wrapper, 'claudecode')
    expect(wrapper.find('[data-testid="connect-ai-quick"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="connect-ai-oauth"]').get('[data-testid="connect-ai-oauth-code"]').text()).toContain('claude mcp add --transport http panelalpha')
    expect(wrapper.get('[data-testid="connect-ai-oauth"]').text()).not.toContain('YOUR_TOKEN')
    expect(wrapper.find('[data-testid="connect-ai-manual-toggle"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-create-token"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows Cursor\'s numbered steps with the mcp.json code on the Community panel, no install button', async () => {
    const wrapper = await mountView(true)

    await pickTile(wrapper, 'cursor')

    const oauth = wrapper.get('[data-testid="connect-ai-oauth"]')
    expect(oauth.find('[data-testid="connect-ai-oauth-install"]').exists()).toBe(false)
    expect(oauth.findAll('[data-testid="connect-ai-oauth-step-num"]').map(node => node.text())).toEqual(['1', '2', '3', '4'])
    expect(oauth.findAll('[data-testid="connect-ai-oauth-step-title"]').map(node => node.text())).toEqual([
      'heading.connectAi.oauth.cursor.addTitle',
      'heading.connectAi.steps.addPanelAlpha',
      'heading.connectAi.oauth.signInTitle',
      'heading.connectAi.oauth.approveTitle',
    ])
    expect(oauth.get('[data-testid="connect-ai-oauth-code"]').text()).toContain('"mcpServers"')
    wrapper.unmount()
  })

  it('shows VS Code\'s command, the mcp.json alternative and the sign-in steps on the Community panel', async () => {
    const wrapper = await mountView(true)

    await pickTile(wrapper, 'vscode')

    const oauth = wrapper.get('[data-testid="connect-ai-oauth"]')
    expect(oauth.find('[data-testid="connect-ai-oauth-install"]').exists()).toBe(false)
    expect(oauth.findAll('[data-testid="connect-ai-oauth-step-num"]').map(node => node.text())).toEqual(['1', '2', '3'])
    const codes = oauth.findAll('[data-testid="connect-ai-oauth-code"]').map(node => node.text())
    expect(codes[0]).toMatch(/^code --add-mcp '\{"name":"panelalpha","type":"http","url":".+\/mcp"\}'$/)
    expect(codes[1]).toContain('"servers"')
    expect(oauth.get('[data-testid="connect-ai-oauth-or"]').text()).toBe('heading.connectAi.oauth.vscode.orConfig')
    expect(oauth.findAll('[data-testid="connect-ai-oauth-copy"]')).toHaveLength(2)
    wrapper.unmount()
  })

  it('copies an OAuth code block with the icon button inside the well, not a Copy button', async () => {
    const wrapper = await mountView(true)

    await pickVariant(wrapper, 'claudecode')
    const well = wrapper.get('[data-testid="connect-ai-oauth-code"]').element.parentElement!
    expect(well.classList).toContain('well')
    const copy = well.querySelector('[data-testid="connect-ai-oauth-copy"]')!
    expect(copy).not.toBeNull()
    expect(copy.tagName).toBe('BUTTON')
    expect(copy.textContent!.trim()).toBe('')
    expect(copy.getAttribute('aria-label')).toBe('button.copy')
    expect(wrapper.get('[data-testid="connect-ai-oauth"]').text()).not.toContain('button.copy')
    wrapper.unmount()
  })

  it('shows the Claude app\'s connector steps on the Community panel instead of "can\'t connect yet"', async () => {
    const free = await mountView(true)
    await click(free, 'connect-ai-steps-title')
    expect(free.find('[data-testid="connect-ai-claude-notice"]').exists()).toBe(false)
    expect(free.get('[data-testid="connect-ai-oauth"]').find('[data-testid="connect-ai-oauth-url"]').exists()).toBe(true)
    free.unmount()

    const paid = await mountView(false)
    await pickVariant(paid, 'claude')
    expect(paid.find('[data-testid="connect-ai-claude-notice"]').exists()).toBe(true)
    expect(paid.find('[data-testid="connect-ai-use-token"]').exists()).toBe(false)
    paid.unmount()
  })
})

describe('ConnectAiView code wells', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('draws the one-line Claude Code command as the URL well: one line, text and copy icon centred', async () => {
    const wrapper = await mountView(true)

    await pickVariant(wrapper, 'claudecode')
    const code = wrapper.get('[data-testid="connect-ai-oauth-code"]')
    expect(code.element.tagName).toBe('CODE')
    const well = wellOf(code)
    expect([...well.classList]).toEqual(expect.arrayContaining(['well', 'well--gray', 'd-flex', 'align-center', 'py-2', 'px-4']))
    expect(well.classList).not.toContain('align-start')
    expect(well.classList).not.toContain('mcp-code-well--block')
    expect(well.querySelector('[data-testid="connect-ai-oauth-copy"]')!.getAttribute('aria-label')).toBe('button.copy')

    await pickTile(wrapper, 'chatgpt')
    const urlWell = wellOf(wrapper.get('[data-testid="connect-ai-oauth-url"]'))
    expect(urlWell.className).toBe(well.className)
    expect(urlWell.querySelector('button')!.getAttribute('aria-label')).toBe('button.copyUrl')
    wrapper.unmount()
  })

  it('keeps a multi-line config a block with the copy icon at its first line, and no empty margin in it', async () => {
    const wrapper = await mountView(true)
    await pickTile(wrapper, 'cursor')

    const code = wrapper.get('[data-testid="connect-ai-oauth-code"]')
    expect(code.element.tagName).toBe('PRE')
    const well = wellOf(code)
    expect([...well.classList]).toEqual(expect.arrayContaining(['well', 'well--gray', 'd-flex', 'align-start', 'py-2', 'px-4', 'mcp-code-well--block']))
    expect(well.children).toHaveLength(2)
    expect(well.lastElementChild!.querySelector('[data-testid="connect-ai-oauth-copy"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('uses the same well for every code step without One-click connect: the copy icon, never a Copy button', async () => {
    const wrapper = await mountView(false)

    const code = wrapper.get('[data-testid="connect-ai-code"]')
    expect(code.element.tagName).toBe('PRE')
    expect(wellOf(code).querySelector('[data-testid="connect-ai-copy"]')!.textContent!.trim()).toBe('')
    expect(wrapper.text()).not.toContain('button.copy')
    expect(wrapper.get('[data-testid="connect-ai-replace-token"]').text()).toBe('heading.connectAi.instructions.replaceToken')
    wrapper.unmount()
  })

  it('draws the server URL of the tokens view in the same well', async () => {
    const wrapper = await mountView(true)
    await wrapper.get('[data-testid="connect-ai-sidebar-tokens"]').trigger('click')
    await flushPromises()

    const well = wellOf(wrapper.get('[data-testid="connect-ai-url"]'))
    expect([...well.classList]).toEqual(expect.arrayContaining(['well', 'well--gray', 'align-center', 'mcp-code-well']))
    wrapper.unmount()
  })
})

describe('ConnectAiView Other tool', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  async function openOther (communityPanel = true) {
    const wrapper = await mountView(communityPanel)
    await pickTile(wrapper, 'other')
    return wrapper
  }

  it('shows the OAuth steps with the URL, and the token and its MCP config behind the token link', async () => {
    const wrapper = await openOther()

    expect(wrapper.find('[data-testid="connect-ai-option-token"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="connect-ai-use-token"]').text()).toBe('Create a token')
    const oauth = wrapper.get('[data-testid="connect-ai-oauth"]')
    expect(oauth.findAll('[data-testid="connect-ai-oauth-step-title"]').map(node => node.text())).toEqual([
      'heading.connectAi.steps.other.addServer',
      'heading.connectAi.instructions.other.pasteUrl',
      'heading.connectAi.oauth.approveTitle',
    ])
    expect(oauth.find('[data-testid="connect-ai-oauth-url"]').text()).toContain('/mcp')
    expect(oauth.text()).not.toContain('YOUR_TOKEN')

    await click(wrapper, 'connect-ai-use-token')
    expect(wrapper.get('[data-testid="connect-ai-use-token"]').text()).toBe('Hide the Token Setup')
    const token = wrapper.get('[data-testid="connect-ai-option-token"]')
    expect(token.get('h6').text()).toBe('Set It Up with a Token')
    expect(token.findAll('[data-testid="connect-ai-token-step-num"]').map(node => node.text())).toEqual(['1', '2'])
    const config = token.get('[data-testid="connect-ai-token-code"]')
    expect(JSON.parse(config.text()).mcpServers.panelalpha).toEqual({
      url: expect.stringContaining('/mcp'),
      headers: { Authorization: 'Bearer YOUR_TOKEN' },
    })
    expect(token.find('[data-testid="connect-ai-token-replace-token"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('opens the token dialog from the token way and links the MCP tokens of Settings, API', async () => {
    const wrapper = await openOther()
    await click(wrapper, 'connect-ai-use-token')
    const token = wrapper.get('[data-testid="connect-ai-option-token"]')

    expect(token.get('[data-testid="connect-ai-token-settings-tokens"]').attributes('href')).toBe('/my-account?tab=api')
    await token.get('[data-testid="connect-ai-token-create-token"]').trigger('click')
    await flushPromises()
    expect(document.querySelector('[data-testid="api-token-modal"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('keeps the token steps of a paid panel, with no option headings', async () => {
    const wrapper = await openOther(false)

    expect(wrapper.find('[data-testid="connect-ai-option-oauth"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-create-token"]').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('ConnectAiView MCP switch', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  function access (enabled: boolean): Awaited<ReturnType<typeof getTokenCommandChoice>> {
    return {
      mcp: { enabled, active_tokens: 0 },
      rest: { catalog_available: true, enabled: true, active_tokens: 0 },
      catalog: { mcp: [], rest: [] },
      rest_base_url: 'https://panel.test/api/engine',
    }
  }

  async function select (wrapper: Awaited<ReturnType<typeof mountView>>, key: string): Promise<void> {
    await (key === 'tokens' || key === 'capabilities' ? click(wrapper, `connect-ai-sidebar-${key}`) : pickTile(wrapper, key))
  }

  it('warns on every tool view and the tokens view when MCP is off, with a link to Settings, API', async () => {
    vi.mocked(getTokenCommandChoice).mockResolvedValue(access(false))
    const wrapper = await mountView(true)

    const alert = wrapper.get('[data-testid="connect-ai-mcp-off"]')
    expect(alert.text()).toContain('heading.connectAi.mcpOff.text')
    expect(alert.get('[data-testid="connect-ai-mcp-off-settings"]').attributes('href')).toBe('/my-account?tab=api')
    for (const key of ['claude', 'cursor', 'other', 'tokens']) {
      await select(wrapper, key)
      expect(wrapper.find('[data-testid="connect-ai-mcp-off"]').exists()).toBe(true)
    }
    await select(wrapper, 'capabilities')
    expect(wrapper.find('[data-testid="connect-ai-mcp-off"]').exists()).toBe(false)
    expect(getTokenCommandChoice).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('says nothing when MCP is on, while the read runs, or when it failed', async () => {
    vi.mocked(getTokenCommandChoice).mockResolvedValue(access(true))
    const on = await mountView(true)
    expect(on.find('[data-testid="connect-ai-mcp-off"]').exists()).toBe(false)
    on.unmount()

    vi.mocked(getTokenCommandChoice).mockReturnValue(new Promise(() => {}))
    const pending = await mountView(true)
    expect(pending.find('[data-testid="connect-ai-mcp-off"]').exists()).toBe(false)
    pending.unmount()

    vi.mocked(getTokenCommandChoice).mockRejectedValue(new Error('503'))
    const failed = await mountView(true)
    expect(failed.find('[data-testid="connect-ai-mcp-off"]').exists()).toBe(false)
    failed.unmount()
  })

  it('leaves a panel without the command choice without the warning and without the read', async () => {
    vi.mocked(getTokenCommandChoice).mockResolvedValue(access(false))
    const wrapper = await mountView(false)

    expect(wrapper.find('[data-testid="connect-ai-mcp-off"]').exists()).toBe(false)
    expect(getTokenCommandChoice).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})

describe('ConnectAiView Connect to Claude', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('opens Claude\'s connector dialog in a new tab above the folded steps by hand, which end with the approval', async () => {
    const wrapper = await mountView(true)

    const oauth = wrapper.get('[data-testid="connect-ai-oauth"]')
    expect(oauth.find('[data-testid="connect-ai-oauth-step-title"]').exists()).toBe(false)
    expect(oauth.get('[data-testid="connect-ai-steps-title"]').attributes('aria-expanded')).toBe('false')
    await click(wrapper, 'connect-ai-steps-title')
    expect(oauth.get('[data-testid="connect-ai-steps-title"]').attributes('aria-expanded')).toBe('true')
    const link = oauth.get('[data-testid="connect-ai-connect-link"]')
    const url = oauth.get('[data-testid="connect-ai-oauth-url"]').text()
    expect(link.text()).toBe('heading.connectAi.oauth.claude.connectButton')
    expect(link.attributes('href')).toBe(claudeConnectorUrl(url))
    expect(link.attributes('href')).toBe(`https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=PanelAlpha&connectorUrl=${encodeURIComponent(url)}`)
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toBe('noopener')
    // jsdom cannot see the icon color; it is measured in the Playwright spec.
    const icons = link.findAll('.ca-oauth__icon')
    expect(icons).toHaveLength(1)
    expect(icons[0].element.parentElement?.lastElementChild).toBe(icons[0].element)
    expect(link.html().indexOf('ca-oauth__icon')).toBeGreaterThan(link.html().indexOf('connectButton'))
    expect(oauth.get('[data-testid="connect-ai-steps-title"]').text()).toBe('heading.connectAi.oauth.claude.byHandTitle')
    expect(oauth.findAll('[data-testid="connect-ai-oauth-step-title"]').map(node => node.text())).toEqual([
      'heading.connectAi.oauth.claude.addTitle',
      'heading.connectAi.instructions.other.pasteUrl',
      'heading.connectAi.oauth.approveTitle',
    ])
    const html = oauth.html()
    expect(html.indexOf('connect-ai-connect-link')).toBeLessThan(html.indexOf('connect-ai-oauth-step-title'))
    wrapper.unmount()
  })

  it('offers no connect link to the other tools or without One-click connect', async () => {
    const free = await mountView(true)
    await pickTile(free, 'chatgpt')
    expect(free.find('[data-testid="connect-ai-connect-link"]').exists()).toBe(false)
    free.unmount()

    const paid = await mountView(false)
    await pickVariant(paid, 'claude')
    expect(paid.find('[data-testid="connect-ai-connect-link"]').exists()).toBe(false)
    expect(paid.find('[data-testid="connect-ai-claude-notice"]').exists()).toBe(true)
    paid.unmount()
  })
})

describe('ConnectAiView tokens of one id on two Engines', () => {
  // Two Engines (Multi) number their tokens apart: token 7 of Engine 1 and token 7 of Engine 2 are two tokens.
  const TWINS = [
    { id: 7, engine_id: 1, name: 'Laptop', last_used_at: null, revoked_at: null, created_at: '2026-10-01T10:00:00Z' },
    { id: 7, engine_id: 2, name: 'Server', last_used_at: null, revoked_at: null, created_at: '2026-10-02T10:00:00Z' },
  ]

  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue(TWINS)
    vi.mocked(revokeToken).mockResolvedValue(undefined)
    vi.mocked(deleteToken).mockResolvedValue(undefined)
    vi.mocked(listTokenActivity).mockResolvedValue({ data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 10 } })
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  async function openTokens () {
    const wrapper = await mountView(true)
    await wrapper.get('[data-testid="connect-ai-sidebar-tokens"]').trigger('click')
    await flushPromises()
    return wrapper
  }

  function rowOf (wrapper: Awaited<ReturnType<typeof mountView>>, name: string) {
    return wrapper.findAll('[data-testid="connect-ai-tokens"] tbody tr').find(row => row.find('[data-testid="connect-ai-token-name"]').text() === name)!
  }

  async function confirm (submit: string): Promise<void> {
    document.querySelector<HTMLInputElement>('[data-testid="connect-ai-confirm"] input')!.click()
    await flushPromises()
    document.querySelector<HTMLButtonElement>(`[data-testid="${CSS.escape(submit)}"]`)!.click()
    await flushPromises()
  }

  it('lists both tokens and revokes the one of the row on its own Engine', async () => {
    const wrapper = await openTokens()
    expect(wrapper.findAll('[data-testid="connect-ai-token-name"]').map(name => name.text())).toEqual(['Laptop', 'Server'])

    await rowOf(wrapper, 'Server').get('[data-testid="connect-ai-token-revoke"]').trigger('click')
    await flushPromises()
    await confirm('connect-ai-revoke-submit')

    expect(revokeToken).toHaveBeenCalledExactlyOnceWith(7, 2)
    wrapper.unmount()
  })

  it('deletes the one of the row on its own Engine', async () => {
    const wrapper = await openTokens()

    await rowOf(wrapper, 'Laptop').get('[data-testid="connect-ai-token-delete"]').trigger('click')
    await flushPromises()
    await confirm('connect-ai-delete-submit')

    expect(deleteToken).toHaveBeenCalledExactlyOnceWith(7, 1)
    wrapper.unmount()
  })

  it('offers both in the activity filter and filters by the picked one\'s Engine', async () => {
    const wrapper = await mountView(true)
    await wrapper.get('[data-testid="connect-ai-sidebar-activity-log"]').trigger('click')
    await flushPromises()

    const select = wrapper.findComponent({ name: 'VSelect' })
    expect(select.props('items')).toEqual([{ title: 'Laptop', value: '1:7' }, { title: 'Server', value: '2:7' }])
    select.vm.$emit('update:modelValue', '2:7')
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 1, token_ids: [7], engine_id: 2 })

    select.vm.$emit('update:modelValue', '1:7')
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 1, token_ids: [7], engine_id: 1 })
    wrapper.unmount()
  })
})

describe('ConnectAiView token dialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(listTokens).mockResolvedValue([])
    vi.mocked(listUserApiProjects).mockResolvedValue([
      { username: 'shop', name: 'Shop', domain: 'shop.example.com' },
      { username: 'blog', name: null, domain: null },
    ])
    vi.spyOn(window, 'scrollTo').mockImplementation(() => {})
    window.innerWidth = 1500
  })

  afterEach(() => {
    window.innerWidth = width
  })

  function el<T extends HTMLElement = HTMLElement> (testid: string): T | null {
    return document.querySelector<T>(`[data-testid="${CSS.escape(testid)}"]`)
  }

  async function check (testid: string): Promise<void> {
    el(testid)!.querySelector('input')!.click()
    await flushPromises()
  }

  it('creates a token limited to the projects picked in the shared dialog, with the owner\'s commands', async () => {
    vi.mocked(getTokenCommandChoice).mockResolvedValue(accessFixture())
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture({ id: 9, name: 'Laptop', projects: ['shop'] }), plain_text_token: 'mcp-secret' })
    const wrapper = await mountView(true)
    await click(wrapper, 'connect-ai-sidebar-tokens')
    await click(wrapper, 'connect-ai-create-token')

    expect(el('api-token-modal')!.textContent).toContain('settings.api.mcp.createTitle')
    expect(el('api-token-access-some')).not.toBeNull()
    const name = el<HTMLInputElement>('api-token-name')!.querySelector('input')!
    name.value = 'Laptop'
    name.dispatchEvent(new Event('input'))
    await check('api-token-projects-some')
    await check('api-token-project-shop')
    const reads = vi.mocked(listTokens).mock.calls.length
    el<HTMLButtonElement>('api-token-submit')!.click()
    await flushPromises()

    expect(createToken).toHaveBeenCalledExactlyOnceWith('Laptop', undefined, '90d', ['shop'])
    expect(el('api-token-plain')!.querySelector('input')!.value).toContain('mcp-secret')
    expect(listTokens).toHaveBeenCalledTimes(reads + 1)
    expect(getTokenCommandChoice).toHaveBeenCalledOnce()
    wrapper.unmount()
  })

  it('offers a paid panel\'s user the MCP tools of the user API, and holds Create while they are read', async () => {
    const wrapper = await mountView(false)
    await click(wrapper, 'connect-ai-create-token')

    expect(getTokenCommandChoice).not.toHaveBeenCalled()
    expect(getUserApiMcpCatalogue).toHaveBeenCalledOnce()
    expect(el('api-token-permissions-loading')).not.toBeNull()
    const name = el<HTMLInputElement>('api-token-name')!.querySelector('input')!
    name.value = 'Laptop'
    name.dispatchEvent(new Event('input'))
    await flushPromises()
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    expect(el('api-token-projects-all')).not.toBeNull()
    wrapper.unmount()
  })
})

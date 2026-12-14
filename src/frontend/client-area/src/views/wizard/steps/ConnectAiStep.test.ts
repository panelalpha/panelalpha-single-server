import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useWizardStore } from '@/views/wizard/wizard.store'
import { claudeConnectorUrl } from '@/entities/mcp/connect-ai-tools'
import { mcpServerUrl } from '@/entities/mcp/mcp-url'
import { listTokens, type McpToken } from '@/entities/mcp/mcp.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import ConnectAiStep from './ConnectAiStep.vue'

const openCreate = vi.fn()

vi.mock('@/entities/mcp/mcp.api', () => ({ listTokens: vi.fn() }))

const listTokensMock = vi.mocked(listTokens)
const token = (revoked_at: string | null): McpToken => ({ id: 1, name: 't', revoked_at } as unknown as McpToken)

// The commands of the token dialog: the owner's API settings, read on entry and never answered here.
vi.mock('@/entities/api-access/api-access.api', () => ({ getTokenCommandChoice: vi.fn(() => new Promise(() => {})) }))

vi.mock('@/entities/api-access/ui/ApiTokenModal.vue', () => ({
  default: defineComponent({
    name: 'ApiTokenModalStub',
    props: { kind: String, accessLoading: Boolean },
    emits: ['created'],
    setup: (props, { expose, emit }) => {
      expose({ openCreate })
      return () => h('button', { 'data-testid': 'stub-created', 'data-kind': props.kind, 'onClick': () => emit('created') })
    },
  }),
}))

async function mountStep (prepare?: () => void, oauth = true) {
  vi.stubGlobal('scrollTo', vi.fn())
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().home = { app: editionApp('single-server-community', { connect_ai: { oauth, commands: true } }) } as never
  prepare?.()
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/wizard/connect-ai', component: ConnectAiStep },
      { path: '/wizard/summary', component: { template: '<div />' } },
    ],
  })
  await router.push('/wizard/connect-ai')
  await router.isReady()
  const wrapper = await mountKit(ConnectAiStep, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return { wrapper, router }
}

describe('ConnectAiStep', () => {
  beforeEach(() => {
    openCreate.mockReset()
    listTokensMock.mockReset()
    listTokensMock.mockResolvedValue([])
  })

  it('OAuth on: Claude is selected with the tag, and the steps wait for "by hand"', async () => {
    const { wrapper } = await mountStep()
    expect(wrapper.get('[data-testid=ai-tile-claude]').text()).toContain('One Click')
    expect(wrapper.get('[data-testid=wizard-ai-connect-link]').attributes('href')).toBe(claudeConnectorUrl(mcpServerUrl()))
    expect(wrapper.get('[data-testid=wizard-ai-connect-link]').attributes('target')).toBe('_blank')
    expect(wrapper.get('[data-testid=wizard-ai-connect-link]').attributes('rel')).toContain('noopener')
    expect(wrapper.find('[data-testid=wizard-ai-url]').exists()).toBe(false)
    await wrapper.get('[data-testid=wizard-ai-by-hand]').trigger('click')
    expect(wrapper.get('[data-testid=wizard-ai-url]').text()).toBe(mcpServerUrl())
  })

  it('OAuth on: "Create a token" opens the token steps, and a second click hides them', async () => {
    const { wrapper } = await mountStep()
    expect(wrapper.find('[data-testid=wizard-ai-token-block]').exists()).toBe(false)
    await wrapper.get('[data-testid=wizard-ai-create]').trigger('click')
    expect(wrapper.get('[data-testid=wizard-ai-token-code]').text()).toContain('YOUR_TOKEN')
    await wrapper.get('[data-testid=wizard-ai-create]').trigger('click')
    expect(wrapper.find('[data-testid=wizard-ai-token-block]').exists()).toBe(false)
  })

  it('OAuth on: the token step opens the modal, and token-created keeps "Create a token"', async () => {
    const { wrapper } = await mountStep()
    await wrapper.get('[data-testid=wizard-ai-create]').trigger('click')
    await wrapper.get('[data-testid=wizard-ai-token-create-token]').trigger('click')
    expect(openCreate).toHaveBeenCalledTimes(1)
    await wrapper.get('[data-testid=stub-created]').trigger('click')
    expect(useWizardStore().aiConnected).toBe(true)
    expect(wrapper.find('[data-testid=wizard-ai-connected]').exists()).toBe(true)
    expect(wrapper.find('[data-testid=wizard-ai-create]').exists()).toBe(true)
  })

  it('selecting another tool folds the token steps', async () => {
    const { wrapper } = await mountStep()
    await wrapper.get('[data-testid=wizard-ai-create]').trigger('click')
    await wrapper.get('[data-testid=ai-tile-cursor] input').trigger('change')
    expect(wrapper.find('[data-testid=wizard-ai-token-block]').exists()).toBe(false)
  })

  it('OAuth off: Claude Code is selected, there is no connect link, and the token step opens the modal', async () => {
    const { wrapper } = await mountStep(undefined, false)
    expect(wrapper.find('[data-testid=wizard-ai-connect-link]').exists()).toBe(false)
    expect(wrapper.find('[data-testid=wizard-ai-create]').exists()).toBe(false)
    expect(wrapper.get('[data-testid=ai-tile-claude]').text()).not.toContain('One Click')
    expect(wrapper.get('[data-testid=wizard-ai-code]').text()).toContain('claude mcp add')
    await wrapper.get('[data-testid=wizard-ai-create-token]').trigger('click')
    expect(openCreate).toHaveBeenCalledTimes(1)
  })

  it('a click on ChatGPT, then on the Codex tab, shows the Codex code step', async () => {
    const { wrapper } = await mountStep()
    await wrapper.get('[data-testid=ai-tile-chatgpt] input').trigger('change')
    await wrapper.get('[data-testid=tool-variant-codex]').trigger('click')
    expect(wrapper.get('[data-testid=wizard-ai-code]').text()).toContain('codex mcp add')
  })

  it('shows the link to the Connect AI guide', async () => {
    const { wrapper } = await mountStep()
    const link = wrapper.get('[data-testid=wizard-ai-link]')
    expect(link.attributes('href')).toBe('https://panelalpha.com/documentation/single-server-edition/the-panel/connect-ai/')
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toBe('noopener')
  })

  it('Next shows without a token and leads to Summary', async () => {
    const { wrapper, router } = await mountStep()
    expect(wrapper.find('[data-testid=wizard-ai-skip]').exists()).toBe(false)
    await wrapper.get('[data-testid=wizard-next]').trigger('click')
    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/wizard/summary'))
  })

  it('an active token shows the connected line and Next', async () => {
    listTokensMock.mockResolvedValue([token(null)])
    const { wrapper } = await mountStep()
    expect(wrapper.find('[data-testid=wizard-next]').exists()).toBe(true)
    expect(wrapper.find('[data-testid=wizard-ai-connected]').exists()).toBe(true)
    expect(wrapper.find('[data-testid=wizard-ai-later]').exists()).toBe(false)
  })

  it('announces the connected line with role="status" and keeps aria-live off the howto section', async () => {
    listTokensMock.mockResolvedValue([token(null)])
    const { wrapper } = await mountStep()
    expect(wrapper.get('[data-testid=wizard-ai-connected]').attributes('role')).toBe('status')
    expect(wrapper.get('[data-testid=wizard-ai-howto]').attributes('aria-live')).toBeUndefined()
  })

  it('without a token, the note says AI can be connected later', async () => {
    const { wrapper } = await mountStep()
    expect(wrapper.get('[data-testid=wizard-ai-later]').text()).toBe('You can connect your AI assistant later in Connect AI.')
  })

  it('a revoked token is not "connected", and Next shows', async () => {
    listTokensMock.mockResolvedValue([token('2026-01-01')])
    const { wrapper } = await mountStep()
    expect(wrapper.find('[data-testid=wizard-ai-connected]').exists()).toBe(false)
    expect(wrapper.find('[data-testid=wizard-next]').exists()).toBe(true)
  })

  it('a token revoked since step 3 clears the flag of the store (impl-review F1)', async () => {
    listTokensMock.mockResolvedValue([token('2026-01-01')])
    const { wrapper } = await mountStep(() => useWizardStore().setAiConnected(true))
    expect(useWizardStore().aiConnected).toBe(false)
    expect(wrapper.find('[data-testid=wizard-ai-connected]').exists()).toBe(false)
    expect(wrapper.find('[data-testid=wizard-next]').exists()).toBe(true)
  })

  it('a failed GET keeps what the store knows', async () => {
    listTokensMock.mockRejectedValue(new Error('boom'))
    const { wrapper } = await mountStep(() => useWizardStore().setAiConnected(true))
    expect(wrapper.find('[data-testid=wizard-next]').exists()).toBe(true)
  })

  it('a failed GET shows Next and no connected line', async () => {
    listTokensMock.mockRejectedValue(new Error('boom'))
    const { wrapper } = await mountStep()
    expect(wrapper.find('[data-testid=wizard-ai-connected]').exists()).toBe(false)
    expect(wrapper.find('[data-testid=wizard-next]').exists()).toBe(true)
  })

  it('token-created marks AI as connected and shows the connected line', async () => {
    const { wrapper } = await mountStep()
    await wrapper.get('[data-testid=stub-created]').trigger('click')
    expect(useWizardStore().aiConnected).toBe(true)
    expect(wrapper.find('[data-testid=wizard-ai-connected]').exists()).toBe(true)
    expect(wrapper.find('[data-testid=wizard-next]').exists()).toBe(true)
  })

  it('"Create a token" is disabled while the GET runs', async () => {
    let resolve: (value: McpToken[]) => void = () => {}
    listTokensMock.mockReturnValue(new Promise<McpToken[]>(r => {
      resolve = r
    }))
    const { wrapper } = await mountStep()
    expect(wrapper.get('[data-testid=wizard-ai-create]').attributes('disabled')).toBeDefined()
    resolve([])
    await flushPromises()
    expect(wrapper.get('[data-testid=wizard-ai-create]').attributes('disabled')).toBeUndefined()
  })
})

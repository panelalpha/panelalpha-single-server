import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { connectAiTools, oauthConnect, type ToolKey } from '@/entities/mcp/connect-ai-tools'
import { mountKit } from '@/test/mount-kit'
import McpToolPanel from './McpToolPanel.vue'

const URL = 'https://panel.test/mcp'
const translate = (key: string, options?: { defaultValue?: string }): string => options?.defaultValue ?? key

async function mountPanel (toolKey: ToolKey, oneClick = true) {
  const wrapper = await mountKit(McpToolPanel, {
    props: {
      mcpUrl: URL,
      oauth: oneClick ? oauthConnect(translate, URL)[toolKey] : undefined,
      tool: connectAiTools(translate, URL)[toolKey],
      toolKey,
    },
  })
  await flushPromises()
  return wrapper
}

async function click (wrapper: Awaited<ReturnType<typeof mountPanel>>, testid: string): Promise<void> {
  await wrapper.get(`[data-testid="${testid}"]`).trigger('click')
  await flushPromises()
}

describe('McpToolPanel', () => {
  it('folds the steps by hand under the toggle, which opens and closes them', async () => {
    const wrapper = await mountPanel('claude')

    expect(wrapper.get('[data-testid="connect-ai-connect-link"]').attributes('href')).toContain('claude.ai/customize/connectors')
    expect(wrapper.find('[data-testid="connect-ai-oauth-step-title"]').exists()).toBe(false)
    await click(wrapper, 'connect-ai-steps-title')
    expect(wrapper.find('[data-testid="connect-ai-oauth-step-title"]').exists()).toBe(true)
    await click(wrapper, 'connect-ai-steps-title')
    expect(wrapper.find('[data-testid="connect-ai-oauth-step-title"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the steps at once for a tool with no connect link, and no toggle', async () => {
    const wrapper = await mountPanel('cursor')

    expect(wrapper.find('[data-testid="connect-ai-connect-link"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-steps-title"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-oauth-step-title"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it.each(['claude', 'cursor', 'other'] as const)('opens the token steps behind the token link of %s and hides them again', async tool => {
    const wrapper = await mountPanel(tool)

    expect(wrapper.find('[data-testid="connect-ai-option-token"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="connect-ai-use-token"]').text()).toBe('Create a token')

    await click(wrapper, 'connect-ai-use-token')
    const block = wrapper.get('[data-testid="connect-ai-option-token"]')
    expect(block.find('[data-testid="connect-ai-token-create-token"]').exists()).toBe(true)
    expect(JSON.parse(block.get('[data-testid="connect-ai-token-code"]').text()).mcpServers.panelalpha.url).toBe(URL)
    expect(wrapper.get('[data-testid="connect-ai-use-token"]').text()).toBe('Hide the Token Setup')
    expect(wrapper.emitted('create-token')).toBeUndefined()

    await click(wrapper, 'connect-ai-use-token')
    expect(wrapper.find('[data-testid="connect-ai-option-token"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('emits create-token from the button of the token step only', async () => {
    const wrapper = await mountPanel('cursor')

    await click(wrapper, 'connect-ai-use-token')
    expect(wrapper.emitted('create-token')).toBeUndefined()
    await click(wrapper, 'connect-ai-token-create-token')
    expect(wrapper.emitted('create-token')).toHaveLength(1)
    wrapper.unmount()
  })

  it('folds both toggles again when the tool changes', async () => {
    const wrapper = await mountPanel('claude')

    await click(wrapper, 'connect-ai-steps-title')
    await click(wrapper, 'connect-ai-use-token')
    expect(wrapper.find('[data-testid="connect-ai-option-token"]').exists()).toBe(true)

    await wrapper.setProps({ toolKey: 'claudecode', oauth: oauthConnect(translate, URL).claudecode, tool: connectAiTools(translate, URL).claudecode })
    expect(wrapper.find('[data-testid="connect-ai-option-token"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="connect-ai-use-token"]').text()).toBe('Create a token')

    await wrapper.setProps({ toolKey: 'claude', oauth: oauthConnect(translate, URL).claude, tool: connectAiTools(translate, URL).claude })
    expect(wrapper.find('[data-testid="connect-ai-oauth-step-title"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('emits select from the variant tabs of a two-tool tile', async () => {
    const wrapper = await mountPanel('chatgpt')

    await click(wrapper, 'tool-variant-codex')
    expect(wrapper.emitted('select')).toEqual([['codex']])
    wrapper.unmount()
  })

  it('shows the Claude app notice and no token link without OAuth', async () => {
    const wrapper = await mountPanel('claude', false)

    expect(wrapper.find('[data-testid="connect-ai-claude-notice"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="connect-ai-use-token"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="connect-ai-oauth"]').exists()).toBe(false)
    expect(wrapper.find('.ca-title__icon').exists()).toBe(false)
    await click(wrapper, 'connect-ai-claude-code-instead')
    expect(wrapper.emitted('go-claude-code')).toHaveLength(1)
    wrapper.unmount()
  })
})

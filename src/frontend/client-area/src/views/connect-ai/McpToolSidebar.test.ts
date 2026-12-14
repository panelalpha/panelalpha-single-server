import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { MANAGE_KEYS, type ViewKey } from '@/entities/mcp/connect-ai-tools'
import { mountKit } from '@/test/mount-kit'
import McpToolSidebar from './McpToolSidebar.vue'

const width = window.innerWidth

async function mountSidebar (innerWidth: number, activeView: ViewKey = 'cursor', oneClick = true) {
  window.innerWidth = innerWidth
  const wrapper = await mountKit(McpToolSidebar, {
    props: { activeView, oneClick },
  })
  await flushPromises()
  return wrapper
}

describe('McpToolSidebar', () => {
  beforeEach(() => {
    window.innerWidth = width
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('lista od 1200 px: jedna pozycja narzędzia aktywna dla każdego widoku narzędzia, plus Manage', async () => {
    const wrapper = await mountSidebar(1500)

    expect(wrapper.get('[data-testid="connect-ai-sidebar"]').exists()).toBe(true)
    expect(wrapper.findAll('.v-list-subheader').map(item => item.text()))
      .toEqual(['heading.connectAi.tool.yourTool', 'heading.connectAi.section.manage'])
    expect(wrapper.findAll('.v-list-item').map(item => item.attributes('data-testid')))
      .toEqual(['claude', ...MANAGE_KEYS].map(key => `connect-ai-sidebar-${key}`))
    expect(wrapper.get('[data-testid="connect-ai-sidebar-claude"]').text()).toBe('Connect Your AI Tool')
    expect(wrapper.get('[data-testid="connect-ai-sidebar-claude"]').classes()).toContain('v-list-item--active')

    await wrapper.get('[data-testid="connect-ai-sidebar-tokens"]').trigger('click')
    expect(wrapper.emitted('select')).toEqual([['tokens']])
    wrapper.unmount()
  })

  it('wybór pozycji narzędzia z widoku Manage emituje narzędzie startowe, z widoku narzędzia nic', async () => {
    const withOauth = await mountSidebar(1500, 'tokens', true)
    expect(withOauth.get('[data-testid="connect-ai-sidebar-claude"]').classes()).not.toContain('v-list-item--active')
    await withOauth.get('[data-testid="connect-ai-sidebar-claude"]').trigger('click')
    expect(withOauth.emitted('select')).toEqual([['claude']])
    withOauth.unmount()

    const noOauth = await mountSidebar(1500, 'capabilities', false)
    await noOauth.get('[data-testid="connect-ai-sidebar-claude"]').trigger('click')
    expect(noOauth.emitted('select')).toEqual([['claudecode']])
    noOauth.unmount()

    const onTool = await mountSidebar(1500, 'codex')
    await onTool.get('[data-testid="connect-ai-sidebar-claude"]').trigger('click')
    expect(onTool.emitted('select')).toBeUndefined()
    onTool.unmount()
  })

  it('zakładki poniżej 1200 px: zaznaczenie z activeView, klik emituje select', async () => {
    const wrapper = await mountSidebar(500)

    expect(wrapper.get('[data-testid="connect-ai-tabs"]').exists()).toBe(true)
    expect(wrapper.findAll('.v-tab').map(tab => tab.attributes('data-testid')))
      .toEqual(['claude', ...MANAGE_KEYS].map(key => `connect-ai-tab-${key}`))
    expect(wrapper.get('[data-testid="connect-ai-tab-claude"]').classes()).toContain('v-tab--selected')

    await wrapper.get('[data-testid="connect-ai-tab-capabilities"]').trigger('click')
    expect(wrapper.emitted('select')).toEqual([['capabilities']])
    wrapper.unmount()
  })
})

import type { McpToken } from '@/entities/mcp/mcp.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useConnectAiStore } from '@/entities/mcp/connect-ai.store'
import { listTokens } from '@/entities/mcp/mcp.api'
import { mountKit } from '@/test/mount-kit'
import McpTokensSection from './McpTokensSection.vue'

vi.mock('@/entities/mcp/mcp.api', () => ({ listTokens: vi.fn() }))

const width = window.innerWidth

function token (id: number, name: string, engineId?: number): McpToken {
  return { id, ...(engineId === undefined ? {} : { engine_id: engineId }), name, last_used_at: null, revoked_at: null, created_at: `2026-10-${String(id % 28 + 1).padStart(2, '0')}T10:00:00Z` }
}

async function mountSection (tokens: McpToken[], innerWidth = 1500) {
  Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: innerWidth })
  vi.mocked(listTokens).mockResolvedValue(tokens)
  setActivePinia(createPinia())
  const wrapper = await mountKit(McpTokensSection)
  await flushPromises()
  return wrapper
}

function names (wrapper: Awaited<ReturnType<typeof mountSection>>): string[] {
  return wrapper.findAll('[data-testid="connect-ai-token-name"]').map(name => name.text())
}

describe('McpTokensSection', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  afterEach(() => {
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: width })
  })

  it('lists two tokens of one id on two Engines as two rows, each handed back with its Engine', async () => {
    const laptop = token(7, 'Laptop', 1)
    const server = token(7, 'Server', 2)
    const wrapper = await mountSection([laptop, server])

    expect(names(wrapper)).toEqual(['Laptop', 'Server'])
    const rows = wrapper.findAll('tbody tr')
    await rows[1]!.get('[data-testid="connect-ai-token-revoke"]').trigger('click')
    await rows[0]!.get('[data-testid="connect-ai-token-delete"]').trigger('click')
    expect(wrapper.emitted('token-revoke')).toEqual([[server]])
    expect(wrapper.emitted('token-delete')).toEqual([[laptop]])
    wrapper.unmount()
  })

  it('hands back the token of a mobile card', async () => {
    const laptop = token(7, 'Laptop', 1)
    const server = token(7, 'Server', 2)
    const wrapper = await mountSection([laptop, server], 500)

    const cards = wrapper.findAll('tbody tr')
    await cards[1]!.get('[data-testid="connect-ai-token-revoke"]').trigger('click')
    await cards[0]!.get('[data-testid="connect-ai-token-delete"]').trigger('click')
    expect(wrapper.emitted('token-revoke')).toEqual([[server]])
    expect(wrapper.emitted('token-delete')).toEqual([[laptop]])
    wrapper.unmount()
  })

  it('sorts by the picked column and flips the direction', async () => {
    const wrapper = await mountSection([token(1, 'b'), token(2, 'a'), token(3, 'c')])
    expect(names(wrapper)).toEqual(['a', 'b', 'c'])

    const sort = wrapper.findComponent({ name: 'TableCustomSort' })
    sort.vm.$emit('update:sort-desc', true)
    await flushPromises()
    expect(names(wrapper)).toEqual(['c', 'b', 'a'])

    sort.vm.$emit('update:sort-by', { text: 'created_at', value: 'created_at', sortable: true })
    await flushPromises()
    expect(names(wrapper)).toEqual(['c', 'a', 'b'])
    wrapper.unmount()
  })

  it('pages the tokens, starts over at a new page size, and follows a list that shrank below the page', async () => {
    const many = Array.from({ length: 12 }, (_, index) => token(index + 1, `t${String(index + 1).padStart(2, '0')}`))
    const wrapper = await mountSection(many)
    const footer = wrapper.findComponent({ name: 'DataIteratorFooter' })

    footer.vm.$emit('update:page', 2)
    await flushPromises()
    expect(names(wrapper)).toEqual(['t11', 't12'])

    footer.vm.$emit('update:items-per-page', '25')
    await flushPromises()
    expect(footer.props('page')).toBe(1)
    expect(names(wrapper)).toHaveLength(12)

    footer.vm.$emit('update:items-per-page', 10)
    footer.vm.$emit('update:page', 2)
    await flushPromises()
    vi.mocked(listTokens).mockResolvedValue(many.slice(0, 3))
    await useConnectAiStore().fetchTokens()
    await flushPromises()
    expect(footer.props('page')).toBe(1)
    expect(names(wrapper)).toEqual(['t01', 't02', 't03'])
    wrapper.unmount()
  })
})

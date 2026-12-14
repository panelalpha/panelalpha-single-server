import type { ToolKey } from '@/entities/mcp/connect-ai-tools'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AiToolTiles from './AiToolTiles.vue'

const TILES = ['claude', 'chatgpt', 'cursor', 'vscode', 'windsurf', 'other']

function mountTiles (modelValue: ToolKey, oneClick = true) {
  return mountKit(AiToolTiles, { props: { modelValue, oneClick, label: 'Choose Your AI Tool' } })
}

function checked (wrapper: Awaited<ReturnType<typeof mountTiles>>, group: string): boolean {
  return wrapper.get(`[data-testid="ai-tile-${group}"] input`).element.checked
}

describe('AiToolTiles', () => {
  it('renders the six tiles in order inside a labelled radio group', async () => {
    const wrapper = await mountTiles('claude')

    expect(wrapper.get('[role="radiogroup"]').attributes('aria-label')).toBe('Choose Your AI Tool')
    expect(wrapper.findAll('[data-testid^="ai-tile-"]').map(tile => tile.attributes('data-testid'))).toEqual(TILES.map(key => `ai-tile-${key}`))
    expect(wrapper.get('[data-testid="ai-tile-claude"]').text()).toContain('Claude App or Claude Code')
    expect(wrapper.get('[data-testid="ai-tile-other"]').text()).toContain('Any Tool That Supports MCP')
  })

  it('checks the tile that holds the selected tool, also for a second variant', async () => {
    const wrapper = await mountTiles('codex')

    expect(TILES.filter(key => checked(wrapper, key))).toEqual(['chatgpt'])
  })

  it('shows the "One Click" tag on the Claude tile only, and only with one click', async () => {
    const on = await mountTiles('claude', true)
    const off = await mountTiles('claudecode', false)

    expect(on.findAll('.ai-tiles__tag')).toHaveLength(1)
    expect(on.get('[data-testid="ai-tile-claude"] .ai-tiles__tag').text()).toBe('One Click')
    expect(off.find('.ai-tiles__tag').exists()).toBe(false)
  })

  it('emits the tool a click picks', async () => {
    const wrapper = await mountTiles('cursor', true)

    await wrapper.get('[data-testid="ai-tile-claude"] input').trigger('change')
    await wrapper.get('[data-testid="ai-tile-chatgpt"] input').trigger('change')

    expect(wrapper.emitted('update:model-value')).toEqual([['claude'], ['chatgpt']])
  })

  it('picks Claude Code for the Claude tile without one click', async () => {
    const wrapper = await mountTiles('cursor', false)

    await wrapper.get('[data-testid="ai-tile-claude"] input').trigger('change')

    expect(wrapper.emitted('update:model-value')).toEqual([['claudecode']])
  })

  it('emits nothing when the checked tile is clicked', async () => {
    const wrapper = await mountTiles('codex')

    await wrapper.get('[data-testid="ai-tile-chatgpt"] input').trigger('change')

    expect(wrapper.emitted('update:model-value')).toBeUndefined()
  })
})

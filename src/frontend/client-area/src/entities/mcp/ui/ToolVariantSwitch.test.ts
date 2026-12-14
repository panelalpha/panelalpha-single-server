import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import ToolVariantSwitch from './ToolVariantSwitch.vue'

function mountSwitch (modelValue: 'claude' | 'claudecode' = 'claude') {
  return mountKit(ToolVariantSwitch, { props: { variants: ['claude', 'claudecode'], modelValue, label: 'Select the one you use.' } })
}

describe('ToolVariantSwitch', () => {
  it('renders a labelled group with one toggle button per variant and marks the current one', async () => {
    const wrapper = await mountSwitch('claudecode')

    expect(wrapper.get('[role="group"]').attributes('aria-label')).toBe('Select the one you use.')
    expect(wrapper.findAll('button')).toHaveLength(2)
    expect(wrapper.find('[role="tab"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="tool-variant-claude"]').attributes('aria-pressed')).toBe('false')
    expect(wrapper.get('[data-testid="tool-variant-claudecode"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.get('[data-testid="tool-variant-claudecode"]').classes()).toContain('variant-tabs__tab--on')
    expect(wrapper.get('[data-testid="tool-variant-claude"]').classes()).not.toContain('variant-tabs__tab--on')
  })

  it('labels the buttons with the variant texts', async () => {
    const wrapper = await mountSwitch()

    expect(wrapper.get('[data-testid="tool-variant-claude"]').text()).toBe('Claude App')
    expect(wrapper.get('[data-testid="tool-variant-claudecode"]').text()).toBe('Claude Code')
  })

  it('emits the key of the clicked tab', async () => {
    const wrapper = await mountSwitch()

    await wrapper.get('[data-testid="tool-variant-claudecode"]').trigger('click')

    expect(wrapper.emitted('update:model-value')).toEqual([['claudecode']])
  })
})

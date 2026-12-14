import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import RunningWithErrorsChip from './RunningWithErrorsChip.vue'

describe('RunningWithErrorsChip', () => {
  it('renders the kit chip in warning with the label, attributes on the chip', async () => {
    const wrapper = await mountKit(RunningWithErrorsChip, { attrs: { 'class': 'ml-2', 'data-testid': 'chip' } })
    const chip = wrapper.get('[data-testid="chip"]')
    expect(chip.classes()).toEqual(expect.arrayContaining(['v-chip', 'status-label', 'status-label--warning', 'running-with-errors-chip', 'ml-2']))
    expect(chip.find('.status-label__icon').exists()).toBe(true)
    expect(chip.text()).toBe('message.status.runningWithErrors')
    wrapper.unmount()
  })

  it('shows the explanation and each warning in the tooltip', async () => {
    const wrapper = await mountKit(RunningWithErrorsChip, {
      props: { warnings: ['The application started but did not answer on any port it publishes.', 'The app container restarted 5 times.'] },
      attrs: { 'data-testid': 'chip' },
      attachTo: document.body,
    })
    wrapper.getComponent({ name: 'VTooltip' }).vm.$emit('update:modelValue', true)
    await flushPromises()
    const tooltip = document.body.querySelector('[data-testid="running-with-errors-tooltip"]')
    expect(tooltip?.textContent).toContain('tooltip.instance.runningWithErrors')
    expect([...tooltip!.querySelectorAll('.running-with-errors-chip__warning')].map(line => line.textContent?.trim())).toEqual([
      'The application started but did not answer on any port it publishes.',
      'The app container restarted 5 times.',
    ])
    wrapper.unmount()
  })

  it('names the label and the warnings on the chip itself, outside the hover-only tooltip', async () => {
    const wrapper = await mountKit(RunningWithErrorsChip, {
      props: { warnings: ['The application is running but cannot reach its database.', 'The app container restarted 5 times.'] },
      attrs: { 'data-testid': 'chip' },
    })
    expect(wrapper.get('[data-testid="chip"]').attributes('aria-label')).toBe(
      'message.status.runningWithErrors: The application is running but cannot reach its database. The app container restarted 5 times.',
    )
    wrapper.unmount()

    const bare = await mountKit(RunningWithErrorsChip, { attrs: { 'data-testid': 'chip' } })
    expect(bare.get('[data-testid="chip"]').attributes('aria-label')).toBe('message.status.runningWithErrors')
    bare.unmount()
  })
})

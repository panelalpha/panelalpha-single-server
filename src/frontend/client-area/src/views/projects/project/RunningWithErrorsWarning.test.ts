import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import RunningWithErrorsWarning from './RunningWithErrorsWarning.vue'

const WARNINGS = [
  'The application is running but cannot reach its database.',
  'The app container restarted 5 times.',
]

describe('RunningWithErrorsWarning', () => {
  it('draws nothing for a project that runs cleanly, or before the project is loaded', async () => {
    const clean = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: false, statusWarnings: [] } } })
    expect(clean.find('[data-testid="running-with-errors-warning"]').exists()).toBe(false)

    const none = await mountKit(RunningWithErrorsWarning, { props: { instance: null } })
    expect(none.find('[data-testid="running-with-errors-warning"]').exists()).toBe(false)
  })

  it('shows the label as a warning and every warning of the Engine as text in the page', async () => {
    const wrapper = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: true, statusWarnings: WARNINGS } } })
    const box = wrapper.find('[data-testid="running-with-errors-warning"]')
    expect(box.exists()).toBe(true)
    expect(box.classes()).toContain('app-message--warning')
    expect(box.text()).toContain('message.status.runningWithErrors')
    expect(box.text()).toContain('tooltip.instance.runningWithErrors')
    expect(wrapper.findAll('[data-testid="running-with-errors-warning-item"]').map(item => item.text())).toEqual(WARNINGS)
  })

  it('still says the project runs with errors when the Engine gave no sentence', async () => {
    const wrapper = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: true, statusWarnings: [] } } })
    expect(wrapper.find('[data-testid="running-with-errors-warning"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-testid="running-with-errors-warning-item"]')).toHaveLength(0)
  })
})

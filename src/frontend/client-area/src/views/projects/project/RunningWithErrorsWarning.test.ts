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

  it('shows why a project failed to be made, as an error, and nothing for a failed project without a reason list', async () => {
    const reason = 'The installation failed: A DNS zone already exists for the domain, “example.com”.'
    const wrapper = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: false, failed: true, staging: false, statusWarnings: [reason] } } })
    const box = wrapper.find('[data-testid="failed-project-warning"]')
    expect(box.exists()).toBe(true)
    expect(box.classes()).toContain('app-message--error')
    expect(box.text()).toContain('message.status.instanceInstall.failed')
    expect(wrapper.findAll('[data-testid="failed-project-warning-item"]').map(item => item.text())).toEqual([reason])
    expect(wrapper.find('[data-testid="running-with-errors-warning"]').exists()).toBe(false)

    const staging = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: false, failed: true, staging: true, statusWarnings: [] } } })
    expect(staging.find('[data-testid="failed-project-warning"]').text()).toContain('message.status.staging.failed')
    expect(staging.findAll('[data-testid="failed-project-warning-item"]')).toHaveLength(0)
  })
  it('offers Try again on a failed staging copy only', async () => {
    const staging = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: false, failed: true, staging: true, statusWarnings: [] } } })
    const retry = staging.find('[data-testid="failed-staging-retry"]')
    expect(retry.text()).toContain('button.try')
    await retry.trigger('click')
    expect(staging.emitted('retry-staging')).toEqual([[]])

    const live = await mountKit(RunningWithErrorsWarning, { props: { instance: { runningWithErrors: false, failed: true, staging: false, statusWarnings: [] } } })
    expect(live.find('[data-testid="failed-staging-retry"]').exists()).toBe(false)
  })
})

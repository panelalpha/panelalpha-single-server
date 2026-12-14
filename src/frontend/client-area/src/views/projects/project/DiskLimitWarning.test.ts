import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import DiskLimitWarning from './DiskLimitWarning.vue'

const MB = 1_048_576

function warning (extra: Record<string, unknown> = {}) {
  return {
    over_since: '2026-12-01T10:00:00Z',
    suspend_at: '2026-12-08T10:00:00Z',
    suspended: false,
    usage_bytes: 1200 * MB,
    limit_bytes: 1000 * MB,
    ...extra,
  }
}

describe('DiskLimitWarning', () => {
  it('draws nothing without an episode', async () => {
    const wrapper = await mountKit(DiskLimitWarning, { props: { warning: null } })
    expect(wrapper.find('[data-testid="disk-limit-warning"]').exists()).toBe(false)
  })

  it('warns with the use, the limit and the suspend date', async () => {
    const wrapper = await mountKit(DiskLimitWarning, { props: { warning: warning() } })
    const box = wrapper.find('[data-testid="disk-limit-warning"]')
    expect(box.classes()).toContain('app-message--warning')
    expect(box.text()).toContain('message.diskLimit.over.title')
    expect(box.text()).toContain('message.diskLimit.over.text')
  })

  it('says warn only when there is no suspend date, and suspended once the panel suspended it', async () => {
    const warnOnly = await mountKit(DiskLimitWarning, { props: { warning: warning({ suspend_at: null }) } })
    expect(warnOnly.text()).toContain('message.diskLimit.warnOnly.text')

    const suspended = await mountKit(DiskLimitWarning, { props: { warning: warning({ suspend_at: null, suspended: true }) } })
    expect(suspended.find('[data-testid="disk-limit-warning"]').classes()).toContain('app-message--error')
    expect(suspended.text()).toContain('message.diskLimit.suspended.text')
  })
})

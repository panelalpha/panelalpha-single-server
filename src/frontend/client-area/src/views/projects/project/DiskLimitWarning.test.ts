import i18next from 'i18next'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSessionStore } from '@/shared/session/session.store'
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
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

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

  it('writes the suspend date in the panel\'s date format', async () => {
    useSessionStore().home = { app: { default_date_format: 'DD.MM.YYYY' } } as never
    const dates: unknown[] = []
    vi.spyOn(i18next, 'getFixedT').mockReturnValue(((key: string, options?: { date?: string }) => {
      if (key === 'message.diskLimit.over.text') {
        dates.push(options?.date)
      }
      return key
    }) as never)

    // Local time, as the banner shows it.
    const suspendAt = new Date(2026, 11, 28, 10, 40).toISOString()
    await mountKit(DiskLimitWarning, { props: { warning: warning({ suspend_at: suspendAt }) } })

    expect(dates).toContain('28.12.2026 10:40')
  })

  it('says warn only when there is no suspend date, and suspended once the panel suspended it', async () => {
    const warnOnly = await mountKit(DiskLimitWarning, { props: { warning: warning({ suspend_at: null }) } })
    expect(warnOnly.text()).toContain('message.diskLimit.warnOnly.text')

    const suspended = await mountKit(DiskLimitWarning, { props: { warning: warning({ suspend_at: null, suspended: true }) } })
    expect(suspended.find('[data-testid="disk-limit-warning"]').classes()).toContain('app-message--error')
    expect(suspended.text()).toContain('message.diskLimit.suspended.text')
  })
})

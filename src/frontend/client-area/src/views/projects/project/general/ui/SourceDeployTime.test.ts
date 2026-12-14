import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { formatDate } from '@/shared/time/date-format'
import { fromNow } from '@/shared/time/from-now'
import { mountKit } from '@/test/mount-kit'
import SourceDeployTime from './SourceDeployTime.vue'

const DEPLOYED = '2026-10-20T12:34:56.000000Z'

describe('SourceDeployTime', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    // `fromNow` reads `new Date()`: freeze it one day after the deploy.
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-10-21T12:34:56.000Z'))
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('shows the relative time', async () => {
    const wrapper = await mountKit(SourceDeployTime, { props: { at: DEPLOYED } })

    expect(wrapper.get('.source-deploy-time').text()).toBe(fromNow(DEPLOYED))
    expect(wrapper.text()).toBe('a day ago')
    wrapper.unmount()
  })

  it('shows the full panel date in a tooltip', async () => {
    const wrapper = await mountKit(SourceDeployTime, { props: { at: DEPLOYED }, attachTo: document.body })

    await wrapper.get('.source-deploy-time').trigger('mouseenter')
    await new Promise(resolve => setTimeout(resolve, 300))
    await flushPromises()

    const overlay = document.body.querySelector('.v-overlay--active')
    expect(overlay?.textContent).toContain(formatDate(DEPLOYED, { time: true }))
    wrapper.unmount()
  })

  it('renders nothing for a date that cannot be parsed', async () => {
    const wrapper = await mountKit(SourceDeployTime, { props: { at: 'not a date' } })

    expect(wrapper.find('.source-deploy-time').exists()).toBe(false)
    expect(wrapper.text()).toBe('')
    wrapper.unmount()
  })

  it('renders nothing for an empty date', async () => {
    const wrapper = await mountKit(SourceDeployTime, { props: { at: '' } })

    expect(wrapper.find('.source-deploy-time').exists()).toBe(false)
    expect(wrapper.text()).toBe('')
    wrapper.unmount()
  })
})

import { describe, expect, it, vi } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import ConnectionErrorView from './ConnectionErrorView.vue'

describe('ConnectionErrorView', () => {
  it('says that something went wrong and offers Try again', async () => {
    const wrapper = await mountKit(ConnectionErrorView)

    expect(wrapper.get('[data-testid="connection-error"]').attributes('role')).toBe('alert')
    expect(wrapper.get('[data-testid="connection-error-title"]').text()).not.toBe('')
    expect(wrapper.get('[data-testid="connection-error-info"]').text()).not.toBe('')
    expect(wrapper.get('[data-testid="connection-error-retry"]').element.tagName).toBe('BUTTON')
    wrapper.unmount()
  })

  it('loads the page again from Try again', async () => {
    const reload = vi.fn()
    const wrapper = await mountKit(ConnectionErrorView, { props: { reload } })

    await wrapper.get('[data-testid="connection-error-retry"]').trigger('click')

    expect(reload).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })
})

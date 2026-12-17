import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import FailureReasons from './FailureReasons.vue'

describe('FailureReasons', () => {
  it('lists each reason the server gave, attributes on the list', async () => {
    const reasons = ['The installation failed: The hosting plan is not set.', 'The staging copy failed: Error: \'wp-config.php\' not found.']
    const wrapper = await mountKit(FailureReasons, { props: { reasons }, attrs: { 'class': 'mt-2', 'data-testid': 'reasons' } })
    const list = wrapper.get('[data-testid="reasons"]')
    expect(list.classes()).toEqual(expect.arrayContaining(['failure-reasons', 'mt-2']))
    expect(list.findAll('.failure-reasons__item').map(item => item.text())).toEqual(reasons)
    expect(list.findAll('.failure-reasons__item').map(item => item.attributes('title'))).toEqual(reasons)
    wrapper.unmount()
  })

  it('renders nothing without a reason', async () => {
    const wrapper = await mountKit(FailureReasons, { props: { reasons: [] }, attrs: { 'data-testid': 'reasons' } })
    expect(wrapper.find('[data-testid="reasons"]').exists()).toBe(false)
    expect(wrapper.find('.failure-reasons').exists()).toBe(false)
    wrapper.unmount()
  })
})

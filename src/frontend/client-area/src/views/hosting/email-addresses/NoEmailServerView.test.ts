import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import NoEmailServerView from './NoEmailServerView.vue'

// An e-mail page without an e-mail server does not land on Containers with no word why: this page says why.
describe('NoEmailServerView', () => {
  it('says the plan has no email server', async () => {
    const wrapper = await mountKit(NoEmailServerView)

    const state = wrapper.find('[data-testid="no-email-server"]')
    expect(state.exists()).toBe(true)
    expect(state.text()).toContain('No email server')
    expect(state.text()).toContain('Your plan has no email server')
    wrapper.unmount()
  })
})

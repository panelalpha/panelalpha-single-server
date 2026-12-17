import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import FailedPluginInstalls from './FailedPluginInstalls.vue'

// The failed installs on the Plugins page: each says which plugin and why, and can be dismissed.

const reason = 'Hello Dolly is already installed (as "hello"). Activate it on the Installed tab instead of installing a second copy.'

describe('FailedPluginInstalls', () => {
  it('shows each failed install with the plugin, the failed state and the reason', async () => {
    const wrapper = await mountKit(FailedPluginInstalls, { props: { items: [{ name: 'hello-dolly', title: 'Hello Dolly', message: reason }] } })
    const rows = wrapper.findAll('[data-testid="plugin-failed-install"]')
    expect(rows).toHaveLength(1)
    expect(rows[0]!.attributes('role')).toBe('alert')
    expect(rows[0]!.text()).toContain('Hello Dolly')
    expect(rows[0]!.text()).toContain('message.status.install.failed')
    expect(rows[0]!.get('[data-testid="plugin-failed-install-reason"]').text()).toBe(reason)
    wrapper.unmount()
  })

  it('emits dismiss with the plugin name', async () => {
    const wrapper = await mountKit(FailedPluginInstalls, { props: { items: [{ name: 'hello-dolly', title: 'Hello Dolly', message: reason }] } })
    const button = wrapper.get('[data-testid="plugin-failed-install-dismiss"]')
    expect(button.text()).toBe('button.dismiss')
    await button.trigger('click')
    expect(wrapper.emitted('dismiss')).toEqual([['hello-dolly']])
    wrapper.unmount()
  })

  it('names its test ids after the page it is on (the Themes page)', async () => {
    const wrapper = await mountKit(FailedPluginInstalls, { props: { kind: 'theme', items: [{ name: 'no-such-theme', title: 'no-such-theme', message: 'Error: No themes installed.' }] } })
    expect(wrapper.find('[data-testid="theme-failed-installs"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="theme-failed-install-reason"]').text()).toBe('Error: No themes installed.')
    await wrapper.get('[data-testid="theme-failed-install-dismiss"]').trigger('click')
    expect(wrapper.emitted('dismiss')).toEqual([['no-such-theme']])
    wrapper.unmount()
  })

  it('shows no reason line while the reason is not known yet, and nothing without failed installs', async () => {
    const wrapper = await mountKit(FailedPluginInstalls, { props: { items: [{ name: 'hello-dolly', title: 'hello-dolly', message: null }] } })
    expect(wrapper.find('[data-testid="plugin-failed-install-reason"]').exists()).toBe(false)
    await wrapper.setProps({ items: [] })
    expect(wrapper.find('[data-testid="plugin-failed-installs"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

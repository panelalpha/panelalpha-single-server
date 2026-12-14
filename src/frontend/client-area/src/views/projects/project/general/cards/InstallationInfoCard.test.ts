import type { RawInstance } from '@/entities/project/instance-resource'
import { describe, expect, it } from 'vitest'
import { PRIVILEGES } from '@/entities/privileges/privileges'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { mountKit } from '@/test/mount-kit'
import InstallationInfoCard from './InstallationInfoCard.vue'

// The kit maps t(key) to the key, so the assertions name legacy keys, not English copy.
// The chip and the row texts: `status-label` is the chip, `.source-info-row` a row; the row button is a small AppButton.
// The mapper derives `status` from `version`, `update_details.available_updates` and `plugin_details` (WooCommerce).

const chipOf = (wrapper: Awaited<ReturnType<typeof mountKit>>) => wrapper.find('.v-card-title .status-label')
const rowOf = (wrapper: Awaited<ReturnType<typeof mountKit>>, label: string) => wrapper.findAll('.source-info-row').find(item => item.text().includes(label))!
const installButtons = (wrapper: Awaited<ReturnType<typeof mountKit>>) => wrapper.findAll('.v-btn').filter(button => button.text().includes('button.installNow'))

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 3,
    type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    status: 'active',
    version: '6.5.1',
    privileges: [PRIVILEGES.WORDPRESS_UPDATE, PRIVILEGES.MANAGE_PLUGINS],
    labels: [],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    created_at: '2026-01-01T00:00:00.000Z',
    ...overrides,
  }
}

describe('InstallationInfoCard', () => {
  it('shows the up-to-date state and the disabled current button when nothing needs an update', async () => {
    const instance = toInstanceResource(raw())
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(chipOf(wrapper).text()).toBe('heading.instance.siteDetails.source.upToDate')
    expect(chipOf(wrapper).classes()).toContain('status-label--success')
    expect(rowOf(wrapper, 'general.wordpress').text()).toContain('6.5.1')
    expect(wrapper.text()).not.toContain('button.wordpress.update')
    expect(wrapper.get('.current-button').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('heading.instance.siteDetails.installation.current.wordpress')
    wrapper.unmount()
  })

  it('offers the WordPress update and emits the instance to the frame', async () => {
    const instance = toInstanceResource(raw({ update_details: { available_updates: ['6.5.2'] } }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(chipOf(wrapper).text()).toBe('Update Available')
    expect(chipOf(wrapper).classes()).toContain('status-label--error')
    expect(wrapper.text()).toContain('button.wordpress.update')
    await wrapper.get('.v-btn.bg-primary:not(.v-btn--disabled)').trigger('click')
    const emitted = wrapper.emitted('action-button-update')
    expect(emitted).toHaveLength(1)
    expect(emitted?.[0]).toEqual([instance])
    wrapper.unmount()
  })

  it('offers the WordPress update for a 9.9.0 install with 10.0.0 available', async () => {
    const instance = toInstanceResource(raw({ version: '9.9.0', update_details: { available_updates: ['10.0.0'] } }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(wrapper.text()).toContain('button.wordpress.update')
    expect(chipOf(wrapper).text()).toBe('Update Available')
    wrapper.unmount()
  })

  it('offers the WooCommerce update for a 9.0.0 install with 11.3.0 available, not Updated', async () => {
    const instance = toInstanceResource(raw({ plugin_details: [{ name: 'woocommerce', version: '9.0.0', update_version: '11.3.0', update: 'available' }] }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(wrapper.text()).toContain('button.woocommerce.update')
    // The WooCommerce update makes the chip "Update Available", never "Up to Date".
    expect(chipOf(wrapper).text()).toBe('Update Available')
    expect(wrapper.text()).not.toContain('heading.instance.siteDetails.source.upToDate')
    expect(rowOf(wrapper, 'general.woocommerce').text()).toContain('9.0.0')
    wrapper.unmount()
  })

  it('emits the WooCommerce install for a user with the plugin privilege', async () => {
    const instance = toInstanceResource(raw())
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    // WordPress is installed, so the only "not installed" row is WooCommerce, and its row button is the install shown.
    expect(rowOf(wrapper, 'general.woocommerce').text()).toContain('message.status.install.no')
    const install = installButtons(wrapper)
    expect(install).toHaveLength(1)
    expect(rowOf(wrapper, 'general.woocommerce').findAll('.v-btn')).toHaveLength(1)
    await install[0]!.trigger('click')
    expect(wrapper.emitted('action-button-install-woocommerce')).toHaveLength(1)
    wrapper.unmount()
  })

  it('shows a failed installation with Try Again instead of Install Now', async () => {
    const instance = toInstanceResource(raw({ version: null, async_status: { installation: 'failed' } }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    // The project itself failed: the WordPress row says so with the row button, and WooCommerce offers no install.
    expect(chipOf(wrapper).text()).toBe('message.status.install.failed')
    expect(chipOf(wrapper).classes()).toContain('status-label--error')
    expect(wrapper.get('[data-testid="installation-failed"]').text()).toContain('message.status.install.failed')
    expect(wrapper.get('[data-testid="installation-failed"]').text()).toContain('button.try')
    expect(wrapper.text()).not.toContain('button.installNow')
    expect(wrapper.find('.v-card-actions').exists()).toBe(false)

    await wrapper.get('[data-testid="installation-retry"]').trigger('click')
    expect(wrapper.emitted('action-button-retry')).toEqual([[instance]])
    wrapper.unmount()
  })

  it('hides the WooCommerce install link without the plugin privilege', async () => {
    const instance = toInstanceResource(raw({ privileges: [PRIVILEGES.WORDPRESS_UPDATE] }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(installButtons(wrapper)).toHaveLength(0)
    expect(wrapper.emitted('action-button-install-woocommerce')).toBeUndefined()
    wrapper.unmount()
  })

  it('shows the WooCommerce install in progress instead of Not Installed and its install link', async () => {
    const instance = toInstanceResource(raw())
    instance.setWoocommerceInstalling(true)
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(rowOf(wrapper, 'general.woocommerce').text()).toContain('message.status.install.inProgress')
    expect(wrapper.text()).not.toContain('message.status.install.no')
    expect(installButtons(wrapper)).toHaveLength(0)
    wrapper.unmount()
  })

  it('shows the installed version once the project carries it, whatever the running flag was', async () => {
    const instance = toInstanceResource(raw({ plugin_details: [{ name: 'woocommerce', version: '11.3.0' }] }))
    instance.setWoocommerceInstalling(true)
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(wrapper.text()).toContain('11.3.0')
    expect(wrapper.text()).not.toContain('message.status.install.inProgress')
    expect(wrapper.text()).not.toContain('message.status.install.no')
    wrapper.unmount()
  })

  it('shows the update in progress instead of Not Installed when a running update has no version yet', async () => {
    const instance = toInstanceResource(raw({ version: null, async_status: { update: 'in_progress' } }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(chipOf(wrapper).text()).toBe('message.status.update.inProgress')
    expect(chipOf(wrapper).classes()).toContain('status-label--info')
    // The WordPress row has no version yet, and WooCommerce keeps its install button.
    expect(installButtons(wrapper)).toHaveLength(1)
    wrapper.unmount()
  })

  it('shows the update in progress on the current button when WordPress has a version', async () => {
    const instance = toInstanceResource(raw({ async_status: { update: 'in_progress' } }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(chipOf(wrapper).text()).toBe('message.status.update.inProgress')
    expect(wrapper.get('.current-button').classes()).toContain('v-btn--loading')
    wrapper.unmount()
  })

  it('shows no update button and no action row without the wordpress.update privilege', async () => {
    const instance = toInstanceResource(raw({ privileges: [PRIVILEGES.MANAGE_PLUGINS], update_details: { available_updates: ['6.5.2'] } }))
    const wrapper = await mountKit(InstallationInfoCard, { props: { instance } })

    expect(chipOf(wrapper).text()).toBe('Update Available')
    expect(wrapper.text()).not.toContain('button.wordpress.update')
    expect(wrapper.find('.v-card-actions').exists()).toBe(false)
    wrapper.unmount()
  })
})

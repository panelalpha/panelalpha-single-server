import type { Tunnel } from './tunnels.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as projectSettingsApi from '@/entities/project/project-settings.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import CheckboxBig from '@/shared/ui/buttons/CheckboxBig.vue'
import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
import { mountKit } from '@/test/mount-kit'
import PublicAddressModal from './PublicAddressModal.vue'
import * as tunnelsApi from './tunnels.api'

vi.mock('./tunnels.api', () => ({ listTunnels: vi.fn(), createTunnel: vi.fn(), deleteTunnel: vi.fn() }))

vi.mock('@/entities/project/project-settings.api', async importOriginal => ({
  ...await importOriginal<typeof projectSettingsApi>(),
  listProjectSettings: vi.fn(),
}))

const OWN: Tunnel = { hostname: 'shop.panelalpha.online', provider: 'panelalpha', purpose: 'default', valid_until: null }
const PREVIEW: Tunnel = { hostname: 'preview-abc12345.panelalpha.online', provider: 'panelalpha', purpose: 'preview', valid_until: '2026-12-08T10:00:00Z' }

async function mountModal (isContainer = false) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(PublicAddressModal, {
    props: { isContainer },
    global: { plugins: [pinia], stubs: { RouterLink: { template: '<a class="router-link-stub"><slot /></a>' } } },
  })
  return { wrapper, alerts: useAlertsStore() }
}

type Mounted = Awaited<ReturnType<typeof mountModal>>['wrapper']

async function openModal (wrapper: Mounted) {
  void (wrapper.vm as unknown as { open: (id: number, domain: string) => Promise<void> }).open(9, 'a.test')
  await flushPromises()
}

const modalOf = (wrapper: Mounted) => wrapper.findComponent(BasicModal)

const cardsOf = (wrapper: Mounted) => modalOf(wrapper).findAllComponents(CheckboxBig)

async function pickProvider (wrapper: Mounted, provider: string) {
  cardsOf(wrapper).find(card => card.attributes('data-testid') === `public-address-provider-${provider}`)!.vm.$emit('check', true)
  await flushPromises()
}

type FieldShape = { name: string, placeholder?: string, required?: boolean }
const fieldShapes = (wrapper: Mounted) => modalOf(wrapper).findAllComponents(BasicModalField).map(field => field.props('field') as FieldShape)

async function clickAdd (wrapper: Mounted) {
  await modalOf(wrapper).get('[data-testid="public-address-add"]').trigger('click')
  await flushPromises()
}

describe('PublicAddressModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(tunnelsApi.listTunnels).mockResolvedValue([OWN, PREVIEW])
    vi.mocked(tunnelsApi.createTunnel).mockResolvedValue(undefined)
    vi.mocked(tunnelsApi.deleteTunnel).mockResolvedValue(undefined)
    vi.mocked(projectSettingsApi.listProjectSettings).mockResolvedValue([
      { key: 'cloudflare-api-token', value: null, set: false, secret: true },
    ])
  })

  it('lists the tunnels of the domain when it opens', async () => {
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    expect(tunnelsApi.listTunnels).toHaveBeenCalledWith(9, 'a.test')
    const rows = modalOf(wrapper).findAll('[data-testid="public-address-row"]')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('shop.panelalpha.online')
    wrapper.unmount()
  })

  it('shows the Preview tunnel as used by Preview, without a delete button', async () => {
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    const [own, preview] = modalOf(wrapper).findAll('[data-testid="public-address-row"]')
    expect(own!.find('[data-testid="public-address-delete"]').exists()).toBe(true)
    // Each delete button is named with its address, so a screen reader can tell the rows apart.
    expect(own!.get('[data-testid="public-address-delete"]').attributes('aria-label')).toBe(`button.publicAddress.delete: ${OWN.hostname}`)
    expect(preview!.find('[data-testid="public-address-delete"]').exists()).toBe(false)
    expect(preview!.findComponent(StatusLabel).text()).toBe('heading.hosting.domains.publicAddress.usedByPreview')
    expect(own!.findComponent(StatusLabel).exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows no provider cards on a classic project, asks for no token and adds a PanelAlpha address', async () => {
    const { wrapper } = await mountModal(false)
    await openModal(wrapper)

    expect(modalOf(wrapper).find('[data-testid="public-address-providers"]').exists()).toBe(false)
    expect(cardsOf(wrapper)).toHaveLength(0)
    expect(projectSettingsApi.listProjectSettings).not.toHaveBeenCalled()

    await clickAdd(wrapper)
    expect(tunnelsApi.createTunnel).toHaveBeenCalledWith(9, 'a.test', expect.objectContaining({ provider: 'panelalpha' }))
    wrapper.unmount()
  })

  it('shows the PanelAlpha Online and Cloudflare cards on a container project, PanelAlpha checked', async () => {
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)

    expect(modalOf(wrapper).find('[data-testid="public-address-providers"]').exists()).toBe(true)
    const cards = cardsOf(wrapper)
    expect(cards.map(card => card.attributes('data-testid'))).toEqual(['public-address-provider-panelalpha', 'public-address-provider-cloudflare'])
    expect(cards.map(card => card.props('checked'))).toEqual([true, false])
    expect(cards.map(card => card.props('title'))).toEqual([
      'heading.hosting.domains.publicAddress.provider.panelalpha',
      'heading.hosting.domains.publicAddress.provider.cloudflare',
    ])
    expect(cards[0]!.text()).toContain('heading.hosting.domains.publicAddress.providerHint.panelalpha')
    expect(cards[1]!.text()).toContain('heading.hosting.domains.publicAddress.providerHint.cloudflare')

    await pickProvider(wrapper, 'cloudflare')
    expect(cardsOf(wrapper).map(card => card.props('checked'))).toEqual([false, true])
    wrapper.unmount()
  })

  it('is 640px wide and puts the address name and the lifetime side by side', async () => {
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)

    expect(modalOf(wrapper).classes()).toContain('card-width-640')
    const fields = modalOf(wrapper).get('[data-testid="public-address-fields"]')
    expect(fields.findAllComponents(BasicModalField)).toHaveLength(2)
    expect(fieldShapes(wrapper).map(field => field.name)).toEqual(['hostname', 'ttl_minutes'])
    wrapper.unmount()
  })

  it('makes the hostname required with the Cloudflare placeholder when Cloudflare is picked', async () => {
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)
    expect(fieldShapes(wrapper)[0]).toMatchObject({ required: false, placeholder: 'heading.hosting.domains.publicAddress.form.hostnamePlaceholder.panelalpha' })

    await pickProvider(wrapper, 'cloudflare')

    expect(fieldShapes(wrapper)[0]).toMatchObject({ required: true, placeholder: 'heading.hosting.domains.publicAddress.form.hostnamePlaceholder.cloudflare' })
    wrapper.unmount()
  })

  it('puts a copy button with the full URL on every row', async () => {
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    const rows = modalOf(wrapper).findAll('[data-testid="public-address-row"]')
    const texts = rows.map(row => row.findComponent(CopyTextButton).props('text'))
    expect(texts).toEqual(['https://shop.panelalpha.online/', 'https://preview-abc12345.panelalpha.online/'])
    expect(rows[0]!.get('[data-testid="public-address-copy"]').attributes('aria-label')).toBe(`button.publicAddress.copy: ${OWN.hostname}`)
    wrapper.unmount()
  })

  it('shows the icon of its provider before the provider line of each row, none for an unknown provider', async () => {
    const unknown: Tunnel = { hostname: 'x.example.test', provider: 'other' as Tunnel['provider'], purpose: 'default', valid_until: null }
    vi.mocked(tunnelsApi.listTunnels).mockResolvedValue([OWN, { ...OWN, hostname: 'cf.example.test', provider: 'cloudflare' }, unknown])
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    const metas = modalOf(wrapper).findAll('[data-testid="public-address-meta"]')
    const icons = metas.map(meta => meta.findComponent({ name: 'VIcon' }))
    expect(icons.map(icon => (icon.exists() ? icon.props('icon') : null))).toEqual(['$panelalphaMark', '$cloudflare', null])
    expect(metas[0]!.find('[data-testid="public-address-row-icon"]').attributes('aria-hidden')).toBe('true')
    wrapper.unmount()
  })

  it('shows the icon of its provider on each card', async () => {
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)

    const cards = cardsOf(wrapper)
    expect(cards[0]!.findComponent('[data-testid="public-address-provider-icon-panelalpha"]').props('icon')).toBe('$panelalphaMark')
    expect(cards[1]!.findComponent('[data-testid="public-address-provider-icon-cloudflare"]').props('icon')).toBe('$cloudflare')
    wrapper.unmount()
  })

  it('shows the provider and the expiry under the address, with the full date on hover', async () => {
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    const [own, preview] = modalOf(wrapper).findAll('[data-testid="public-address-meta"]')
    // `valid_until: null` never ends: no date to show on hover.
    expect(own!.text()).toContain('heading.hosting.domains.publicAddress.meta.never')
    expect(own!.attributes('title')).toBe('')
    expect(preview!.text()).toContain('heading.hosting.domains.publicAddress.meta.expires')
    expect(preview!.attributes('title')).toBeTruthy()
    wrapper.unmount()
  })

  it('tells to set the token first and keeps Add off when Cloudflare is picked and no token is set', async () => {
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)
    expect(modalOf(wrapper).find('[data-testid="public-address-token-hint"]').exists()).toBe(false)

    await pickProvider(wrapper, 'cloudflare')

    expect(modalOf(wrapper).find('[data-testid="public-address-token-hint"]').exists()).toBe(true)
    expect(modalOf(wrapper).get('[data-testid="public-address-add"]').attributes('disabled')).toBeDefined()
    await clickAdd(wrapper)
    expect(tunnelsApi.createTunnel).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('shows no hint when the token is set', async () => {
    vi.mocked(projectSettingsApi.listProjectSettings).mockResolvedValue([{ key: 'cloudflare-api-token', value: '***', set: true, secret: true }])
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)

    await pickProvider(wrapper, 'cloudflare')

    expect(modalOf(wrapper).find('[data-testid="public-address-token-hint"]').exists()).toBe(false)
    expect(modalOf(wrapper).get('[data-testid="public-address-add"]').attributes('disabled')).toBeUndefined()
    wrapper.unmount()
  })

  it('does not block Add when the settings cannot be read', async () => {
    vi.mocked(projectSettingsApi.listProjectSettings).mockRejectedValue(new Error('network'))
    const { wrapper } = await mountModal(true)
    await openModal(wrapper)

    await pickProvider(wrapper, 'cloudflare')

    expect(modalOf(wrapper).find('[data-testid="public-address-token-hint"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('adds a PanelAlpha address with no name, then reloads the list and says so', async () => {
    const { wrapper, alerts } = await mountModal()
    await openModal(wrapper)
    vi.mocked(tunnelsApi.listTunnels).mockClear()

    await clickAdd(wrapper)

    expect(tunnelsApi.createTunnel).toHaveBeenCalledWith(9, 'a.test', { provider: 'panelalpha', purpose: 'default', ttl_minutes: 1440 })
    expect(tunnelsApi.listTunnels).toHaveBeenCalledTimes(1)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.hosting.publicAddress.add.success' })
    wrapper.unmount()
  })

  it('shows the refusal of an add inside the dialog', async () => {
    vi.mocked(tunnelsApi.createTunnel).mockRejectedValue({ response: { status: 409, data: { message: 'That name is taken.', error_code: 'tunnel_hostname_unavailable' } } })
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    await clickAdd(wrapper)

    expect(modalOf(wrapper).get('[data-testid="modal-error"]').text()).toBe('That name is taken.')
    wrapper.unmount()
  })

  it('removes an address and drops its row', async () => {
    const { wrapper, alerts } = await mountModal()
    await openModal(wrapper)

    await modalOf(wrapper).get('[data-testid="public-address-delete"]').trigger('click')
    await flushPromises()

    expect(tunnelsApi.deleteTunnel).toHaveBeenCalledWith(9, 'a.test', 'shop.panelalpha.online')
    expect(modalOf(wrapper).findAll('[data-testid="public-address-row"]')).toHaveLength(1)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.hosting.publicAddress.delete.success' })
    wrapper.unmount()
  })

  it('keeps the row and shows the message when a delete is refused', async () => {
    vi.mocked(tunnelsApi.deleteTunnel).mockRejectedValue({ response: { status: 502, data: { message: 'Cloudflare is not reachable.' } } })
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    await modalOf(wrapper).get('[data-testid="public-address-delete"]').trigger('click')
    await flushPromises()

    expect(modalOf(wrapper).findAll('[data-testid="public-address-row"]')).toHaveLength(2)
    expect(modalOf(wrapper).get('[data-testid="modal-error"]').text()).toBe('Cloudflare is not reachable.')
    wrapper.unmount()
  })

  it('shows the message when the list cannot be read', async () => {
    vi.mocked(tunnelsApi.listTunnels).mockRejectedValue({ response: { status: 404, data: { message: 'No such domain.' } } })
    const { wrapper } = await mountModal()
    await openModal(wrapper)

    expect(modalOf(wrapper).get('[data-testid="public-address-list-error"]').text()).toBe('No such domain.')
    wrapper.unmount()
  })
})

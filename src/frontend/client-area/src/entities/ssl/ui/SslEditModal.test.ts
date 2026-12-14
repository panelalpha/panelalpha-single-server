import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import SslEditModal from './SslEditModal.vue'

const api = vi.hoisted(() => ({
  getCertificateEligibility: vi.fn(),
  getInstalledCertificate: vi.fn(),
  getDetectedCertificate: vi.fn(),
  installCertificate: vi.fn(),
  listSslOffers: vi.fn(),
  orderCertificate: vi.fn(),
  removeCertificate: vi.fn(),
  resetCertificateCache: vi.fn(),
  retryCertificate: vi.fn(),
}))

vi.mock('@/entities/ssl/ssl-certificates.api', () => api)

interface Opened {
  open: (payload: Record<string, unknown>) => Promise<void>
}

const row = { domain: 'a.test' }
const certificate = { self_signed: false, name_match: true, issuer_name: 'CA' }
const basePayload = { domain: 'a.test', serverAccountId: 11, sourceItem: row, sslInstalledCert: certificate, sslDetectedCert: certificate }

const body = () => document.body
const button = (index: number) => body().querySelectorAll<HTMLButtonElement>('[data-testid="ssl-edit-modal"] .v-card-actions .v-btn')[index]!

async function mountModal (props: Record<string, unknown> = {}) {
  setActivePinia(createPinia())
  const wrapper = await mountKit(SslEditModal, { props, global: { plugins: [createPinia()] }, attachTo: document.body })
  return { wrapper, modal: wrapper.vm as unknown as Opened }
}

describe('SslEditModal', () => {
  beforeEach(() => {
    for (const fn of Object.values(api)) {
      fn.mockReset()
    }
    api.listSslOffers.mockResolvedValue([{ id: 4, name: 'Lets' }])
    api.getCertificateEligibility.mockResolvedValue({ issuable: null, reason: null })
    api.getInstalledCertificate.mockResolvedValue(null)
    api.getDetectedCertificate.mockResolvedValue(null)
    api.orderCertificate.mockResolvedValue(undefined)
    api.installCertificate.mockResolvedValue(undefined)
    api.retryCertificate.mockResolvedValue(undefined)
    api.removeCertificate.mockResolvedValue({ self_signed: true, name_match: true, issuer_name: 'PanelAlpha' })
    api.resetCertificateCache.mockReset()
  })

  it('waits for the offers, selects the first one and orders it', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open(basePayload)
    await flushPromises()

    expect(body().querySelector('[data-testid="ssl-edit-modal"]')).not.toBeNull()
    expect(button(0).textContent).toContain('button.generate')
    button(0).click()
    await flushPromises()

    expect(api.orderCertificate).toHaveBeenCalledWith(11, 'a.test', 4)
    expect(wrapper.emitted('ssl-certificate-ordered')).toEqual([[row]])
    wrapper.unmount()
  })

  it('does not fetch a certificate the screen passed, and fetches a missing one', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open({ ...basePayload, sslDetectedCert: undefined })
    expect(api.getInstalledCertificate).not.toHaveBeenCalled()
    expect(api.getDetectedCertificate).toHaveBeenCalledWith(11, 'a.test')
    wrapper.unmount()
  })

  it('installs a custom certificate only when its fields are filled', async () => {
    api.listSslOffers.mockResolvedValue([])
    const { wrapper, modal } = await mountModal()
    await modal.open(basePayload)
    await flushPromises()

    expect(button(0).textContent).toContain('button.install')
    button(0).click()
    await flushPromises()
    expect(api.installCertificate).not.toHaveBeenCalled()
    expect(wrapper.emitted('ssl-certificate-installed')).toBeUndefined()
    wrapper.unmount()
  })

  // The Engine's refusal of the pair goes under the field it is about, not on a generic line above the buttons.
  it('shows a refused certificate under its field, and an edit of the field lets it be sent again', async () => {
    api.listSslOffers.mockResolvedValue([])
    api.installCertificate.mockRejectedValue({
      isAxiosError: true,
      response: { status: 422, data: { message: 'Invalid certificate/key', errors: { certificate: ['Invalid certificate/key'] } } },
    })
    const { wrapper, modal } = await mountModal()
    await modal.open(basePayload)
    await flushPromises()

    const field = (name: string) => body().querySelector(`[data-testid="${CSS.escape(`ssl-edit-${name}`)}"]`)!
    const fill = async (name: string, value: string) => {
      const input = field(name).querySelector('textarea')!
      input.value = value
      input.dispatchEvent(new Event('input'))
      await flushPromises()
    }
    await fill('certificate', 'CERT')
    await fill('key', 'KEY')
    button(0).click()
    await flushPromises()

    expect(api.installCertificate).toHaveBeenCalledTimes(1)
    expect(field('certificate').textContent).toContain('Invalid certificate/key')
    expect(field('certificate').classList.contains('v-input--error')).toBe(true)
    expect(field('key').textContent).not.toContain('Invalid certificate/key')
    expect(body().querySelector('[data-testid="ssl-edit-error"]')).toBeNull()

    await fill('certificate', 'CERT2')
    expect(field('certificate').textContent).not.toContain('Invalid certificate/key')
    button(0).click()
    await flushPromises()
    expect(api.installCertificate).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('retries the certificate of a wp-cloud account without a form', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open({ ...basePayload, isWpCloud: true, sslOrderStatus: 'failed' })
    await flushPromises()

    expect(api.listSslOffers).not.toHaveBeenCalled()
    expect(body().querySelector('[data-testid="ssl-edit-modal"] .v-select')).toBeNull()
    button(0).click()
    await flushPromises()

    expect(api.retryCertificate).toHaveBeenCalledWith(11, 'a.test')
    expect(wrapper.emitted('ssl-certificate-ordered')).toEqual([[row]])
    wrapper.unmount()
  })

  it('asks before removing the certificate, then shows the one the domain carries now', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open(basePayload)
    await flushPromises()

    body().querySelector<HTMLButtonElement>('[data-testid="ssl-edit-remove"]')!.click()
    await flushPromises()

    expect(body().querySelector('[data-testid="ssl-remove-confirm-text"]')).not.toBeNull()
    expect(api.removeCertificate).not.toHaveBeenCalled()

    body().querySelector<HTMLButtonElement>('[data-testid="ssl-remove-confirm"]')!.click()
    await flushPromises()

    expect(api.removeCertificate).toHaveBeenCalledWith(11, 'a.test')
    expect(api.resetCertificateCache).toHaveBeenCalledWith(11)
    expect(wrapper.emitted('ssl-certificate-installed')).toEqual([[row]])
    // The dialog stays open and replaces the certificate with the DELETE's answer.
    expect(body().querySelector('[data-testid="ssl-edit-modal"]')).not.toBeNull()
    expect(body().querySelector('[data-testid="ssl-remove-confirm-text"]')).toBeNull()
    expect(body().textContent).toContain('general.sslProvider.selfSigned')
    wrapper.unmount()
  })

  it('does not remove the certificate when the confirmation is cancelled', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open(basePayload)
    await flushPromises()

    body().querySelector<HTMLButtonElement>('[data-testid="ssl-edit-remove"]')!.click()
    await flushPromises()
    body().querySelectorAll<HTMLButtonElement>('[data-testid="ssl-edit-modal"] .v-card-actions .v-btn')[1]!.click()
    await flushPromises()

    expect(api.removeCertificate).not.toHaveBeenCalled()
    expect(body().querySelector('[data-testid="ssl-edit-submit"]')).not.toBeNull()
    expect(body().querySelector('[data-testid="ssl-remove-confirm-text"]')).toBeNull()
    wrapper.unmount()
  })

  it('shows a refusal of the removal in the dialog and keeps it open', async () => {
    api.removeCertificate.mockRejectedValue({
      response: { data: { message: 'This server\'s Engine cannot remove a certificate yet.', errors: { domain: ['This server\'s Engine cannot remove a certificate yet.'] } } },
    })
    const { wrapper, modal } = await mountModal()
    await modal.open(basePayload)
    await flushPromises()

    body().querySelector<HTMLButtonElement>('[data-testid="ssl-edit-remove"]')!.click()
    await flushPromises()
    body().querySelector<HTMLButtonElement>('[data-testid="ssl-remove-confirm"]')!.click()
    await flushPromises()

    expect(body().querySelector('[data-testid="ssl-remove-error"]')?.textContent).toContain('This server\'s Engine cannot remove a certificate yet.')
    expect(wrapper.emitted('ssl-certificate-installed')).toBeUndefined()
    expect(body().querySelector('[data-testid="ssl-remove-confirm-text"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('keeps the installed row on its issuer and shows Wrong DNS for the detected row', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open({
      ...basePayload,
      sslInstalledCert: { self_signed: false, name_match: true, issuer_name: 'Engine CA', points_here: false },
      sslDetectedCert: { self_signed: false, name_match: true, issuer_name: 'Old Host CA', points_here: false },
    })
    await flushPromises()

    const text = body().querySelector('[data-testid="ssl-edit-modal"]')?.textContent ?? ''
    expect(text).toContain('Engine CA')
    expect(text).not.toContain('Old Host CA')
    expect(text.split('message.status.wrongDns')).toHaveLength(2)
    wrapper.unmount()
  })

  it('disables the primary button while an order is in flight', async () => {
    const { wrapper, modal } = await mountModal()
    await modal.open({ ...basePayload, isWpCloud: true, sslOrderStatus: 'pending' })
    await flushPromises()

    expect(button(0).disabled).toBe(true)
    button(0).click()
    expect(api.retryCertificate).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  // A refused order shows in the dialog, not in an alert behind it, and the dialog says why before Generate.
  describe('a name that cannot get a trusted certificate', () => {
    const SHARED = 'This name is under a shared zone; use your own domain or ask the server administrator.'
    const notice = () => body().querySelector('[data-testid="ssl-edit-not-issuable"]')

    it('says why before Generate, and Generate is off', async () => {
      api.getCertificateEligibility.mockResolvedValue({ issuable: false, reason: SHARED })
      const addDomain = vi.fn()
      const changeDomain = vi.fn()
      const { wrapper, modal } = await mountModal({ addDomain, changeDomain })
      await modal.open(basePayload)
      await flushPromises()

      expect(api.getCertificateEligibility).toHaveBeenCalledWith(11, 'a.test')
      expect(notice()?.textContent).toContain(SHARED)
      expect(notice()?.textContent).toContain('A trusted certificate needs a domain of your own.')
      expect(button(0).disabled).toBe(true)
      button(0).click()
      await flushPromises()
      expect(api.orderCertificate).not.toHaveBeenCalled()

      body().querySelector<HTMLAnchorElement>('[data-testid="ssl-edit-change-domain"]')!.click()
      await flushPromises()
      expect(changeDomain).toHaveBeenCalledTimes(1)
      expect(addDomain).not.toHaveBeenCalled()
      wrapper.unmount()
    })

    // The links sit on the orange warning box, so they use its darker theme shade, not the blue info colour (base#412 note 616495).
    it('paints Add Domain and Change Domain in the dark warning colour', async () => {
      api.getCertificateEligibility.mockResolvedValue({ issuable: false, reason: SHARED })
      const { wrapper, modal } = await mountModal({ addDomain: vi.fn(), changeDomain: vi.fn() })
      await modal.open(basePayload)
      await flushPromises()

      const links = [
        body().querySelector('[data-testid="ssl-edit-add-domain"]')!,
        body().querySelector('[data-testid="ssl-edit-change-domain"]')!,
      ]
      for (const link of links) {
        expect(link.classList.contains('text-warning-darken-1')).toBe(true)
        expect(link.classList.contains('text-info')).toBe(false)
      }
      wrapper.unmount()
    })

    it('leaves out the links the screen does not give, and a custom certificate can still be installed', async () => {
      api.getCertificateEligibility.mockResolvedValue({ issuable: false, reason: null })
      const { wrapper, modal } = await mountModal()
      await modal.open(basePayload)
      await flushPromises()

      expect(notice()).not.toBeNull()
      expect(body().querySelector('[data-testid="ssl-edit-not-issuable-reason"]')).toBeNull()
      expect(body().querySelector('[data-testid="ssl-edit-add-domain"]')).toBeNull()
      expect(body().querySelector('[data-testid="ssl-edit-change-domain"]')).toBeNull()
      wrapper.unmount()
    })

    it('shows a refused order (422) in the dialog when the Engine could not say before', async () => {
      api.orderCertificate.mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: SHARED } } })
      const addDomain = vi.fn()
      const { wrapper, modal } = await mountModal({ addDomain })
      await modal.open(basePayload)
      await flushPromises()
      expect(notice()).toBeNull()

      button(0).click()
      await flushPromises()

      expect(notice()?.textContent).toContain(SHARED)
      expect(body().querySelector('[data-testid="ssl-edit-modal"]')).not.toBeNull()
      expect(button(0).disabled).toBe(true)
      expect(wrapper.emitted('ssl-certificate-ordered')).toBeUndefined()

      body().querySelector<HTMLAnchorElement>('[data-testid="ssl-edit-add-domain"]')!.click()
      await flushPromises()
      expect(addDomain).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    })

    it('drops the error line once another provider is picked (PA-1025 F19)', async () => {
      api.orderCertificate.mockRejectedValue({ isAxiosError: true, response: { status: 502, data: { message: 'The server did not answer.' } } })
      const { wrapper, modal } = await mountModal()
      await modal.open(basePayload)
      await flushPromises()

      button(0).click()
      await flushPromises()
      expect(body().querySelector('[data-testid="ssl-edit-error"]')?.textContent).toContain('The server did not answer.')

      wrapper.findComponent({ name: 'VSelect' }).vm.$emit('update:modelValue', 'custom')
      await flushPromises()
      expect(body().querySelector('[data-testid="ssl-edit-error"]')).toBeNull()
      wrapper.unmount()
    })

    it('shows any other failure as the dialog\'s error line and keeps Generate', async () => {
      api.orderCertificate.mockRejectedValue({ isAxiosError: true, response: { status: 502, data: { message: 'The server did not answer.' } } })
      const { wrapper, modal } = await mountModal()
      await modal.open(basePayload)
      await flushPromises()

      button(0).click()
      await flushPromises()

      expect(body().querySelector('[data-testid="ssl-edit-error"]')?.textContent).toContain('The server did not answer.')
      expect(notice()).toBeNull()
      expect(button(0).disabled).toBe(false)
      wrapper.unmount()
    })
  })
})

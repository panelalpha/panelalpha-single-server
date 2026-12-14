import type { SslCheckResult } from '@/entities/ssl/ssl-certificates.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as sslCertificatesApi from '@/entities/ssl/ssl-certificates.api'
import AppMessage from '@/shared/ui/message/AppMessage.vue'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
import { mountKit } from '@/test/mount-kit'
import SslCheckModal from './SslCheckModal.vue'

vi.mock('@/entities/ssl/ssl-certificates.api', () => ({ getSslCheck: vi.fn() }))

const RESULT: SslCheckResult = {
  status: 'expired',
  public: { certificate: { status: 'expired', issuer: 'R3', names: ['a.test'], expires_at: '2026-01-01T00:00:00Z' } },
  engine: { certificate: { status: 'trusted', issuer: 'R3' }, serves_installed: false },
}

async function mountModal () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(SslCheckModal, { global: { plugins: [pinia] } })
  return wrapper
}

describe('SslCheckModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('asks for the check when opened and shows one status label per side', async () => {
    vi.mocked(sslCertificatesApi.getSslCheck).mockResolvedValue(RESULT)
    const wrapper = await mountModal()

    void (wrapper.vm as unknown as { open: (id: number, domain: string) => Promise<void> }).open(9, 'a.test')
    await flushPromises()

    expect(sslCertificatesApi.getSslCheck).toHaveBeenCalledWith(9, 'a.test')
    const labels = wrapper.findAllComponents(StatusLabel)
    expect(labels.map(label => label.props('status'))).toEqual(['error', 'success'])
    expect(wrapper.findComponent(BasicModal).text()).toContain('heading.instance.advanced.security.sslCheck.status.expired')
    expect(wrapper.findComponent(BasicModal).text()).toContain('heading.instance.advanced.security.sslCheck.notInstalled')
    wrapper.unmount()
  })

  it('shows the refusal of the request inside the dialog', async () => {
    vi.mocked(sslCertificatesApi.getSslCheck).mockRejectedValue({ response: { data: { message: 'Not found' } } })
    const wrapper = await mountModal()

    void (wrapper.vm as unknown as { open: (id: number, domain: string) => Promise<void> }).open(9, 'a.test')
    await flushPromises()

    expect(wrapper.findComponent(AppMessage).text()).toBe('Not found')
    expect(wrapper.findComponent(StatusLabel).exists()).toBe(false)
    wrapper.unmount()
  })
})

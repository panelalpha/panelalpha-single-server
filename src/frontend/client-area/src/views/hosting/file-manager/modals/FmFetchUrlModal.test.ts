import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as fmApi from '@/views/hosting/file-manager/file-manager.api'
import { useFileManagerStore } from '@/views/hosting/file-manager/file-manager.store'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import FmFetchUrlModal from './FmFetchUrlModal.vue'

vi.mock('@/views/hosting/file-manager/file-manager.api', () => ({
  fetchUrl: vi.fn(),
}))

function field (name: string): HTMLInputElement {
  const element = document.querySelector<HTMLInputElement>(`[data-testid="fm-fetch-url-${CSS.escape(name)}"] input`)
  if (!element) {
    throw new Error(`${name} input not found`)
  }
  return element
}

function footerButton (key: string): HTMLButtonElement | undefined {
  return Array.from(document.querySelectorAll<HTMLButtonElement>('.basic-modal .v-btn')).find(button => button.textContent?.includes(key))
}

async function type (name: string, value: string): Promise<void> {
  field(name).value = value
  field(name).dispatchEvent(new Event('input'))
  await flushPromises()
}

describe('FmFetchUrlModal', () => {
  let refresh: ReturnType<typeof vi.fn>

  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(fmApi.fetchUrl).mockReset().mockResolvedValue(undefined)
    const store = useFileManagerStore()
    store.accountId = 7
    store.path = 'site'
    refresh = vi.fn().mockResolvedValue(undefined)
    store.refresh = refresh as unknown as typeof store.refresh
  })

  it('needs an http or https URL', async () => {
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()
    expect(footerButton('button.submit')?.disabled).toBe(true)

    await type('url', 'ftp://example.com/a.zip')
    expect(footerButton('button.submit')?.disabled).toBe(true)
    expect(document.body.textContent).toContain('message.fileManager.fetchUrl.invalidUrl')

    await type('url', 'https://example.com/a.zip')
    expect(footerButton('button.submit')?.disabled).toBe(false)
    wrapper.unmount()
  })

  it('fills the file name from the URL until it is edited', async () => {
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()

    await type('url', 'https://example.com/files/plugin.zip')
    expect(field('filename').value).toBe('plugin.zip')

    await type('filename', 'mine.zip')
    await type('url', 'https://example.com/files/other.zip')
    expect(field('filename').value).toBe('mine.zip')
    wrapper.unmount()
  })

  it('sends the URL, the open folder and the file name, then refreshes and closes', async () => {
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()
    await type('url', 'https://example.com/files/plugin.zip')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(fmApi.fetchUrl).toHaveBeenCalledWith(7, { url: 'https://example.com/files/plugin.zip', path: 'site', filename: 'plugin.zip' })
    expect(refresh).toHaveBeenCalled()
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('sends `.` for the top folder, whose store path is empty (the panel refuses an empty path)', async () => {
    useFileManagerStore().path = ''
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()
    await type('url', 'https://example.com/files/plugin.zip')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(fmApi.fetchUrl).toHaveBeenCalledWith(7, { url: 'https://example.com/files/plugin.zip', path: '.', filename: 'plugin.zip' })
    wrapper.unmount()
  })

  it('shows the backend message of a refused host and stays open', async () => {
    vi.mocked(fmApi.fetchUrl).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'This address is not allowed.' } } })
    const alert = vi.spyOn(useAlertsStore(), 'addAlert')
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()
    await type('url', 'http://10.0.0.1/a.zip')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(alert).toHaveBeenCalledWith({ success: false, errorMessage: 'This address is not allowed.' })
    expect(wrapper.emitted('close')).toBeUndefined()
    wrapper.unmount()
  })

  it('writes the 422 message in the dialog, where it stays until the URL changes', async () => {
    vi.mocked(fmApi.fetchUrl).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'The host cannot be reached from the panel.' } } })
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()
    await type('url', 'https://10.10.14.21/favicon.ico')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(document.querySelector('[data-testid="fm-fetch-url-refusal"]')?.textContent).toContain('The host cannot be reached from the panel.')
    expect(wrapper.emitted('close')).toBeUndefined()

    await type('url', 'https://example.com/a.zip')
    expect(document.querySelector('[data-testid="fm-fetch-url-refusal"]')).toBeNull()
    wrapper.unmount()
  })

  it('says the fetch may still run on a 504', async () => {
    vi.mocked(fmApi.fetchUrl).mockRejectedValue({ isAxiosError: true, response: { status: 504, data: {} } })
    const alert = vi.spyOn(useAlertsStore(), 'addAlert')
    const wrapper = await mountKit(FmFetchUrlModal)
    await flushPromises()
    await type('url', 'https://example.com/big.zip')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(alert).toHaveBeenCalledWith({ success: false, errorMessage: 'message.longCallMayStillRun' })
    wrapper.unmount()
  })
})

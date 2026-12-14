import type { FmFile } from '@/views/hosting/file-manager/file-manager.types'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as fmApi from '@/views/hosting/file-manager/file-manager.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import FmPermissionsModal from './FmPermissionsModal.vue'

vi.mock('@/views/hosting/file-manager/file-manager.api', () => ({
  fileMode: vi.fn(),
  changeMode: vi.fn(),
}))

const script: FmFile = { type: 'file', path: 'site/run.sh', basename: 'run.sh', dirname: 'site', filename: 'run', extension: 'sh', size: 1, timestamp: 0 }

function input (): HTMLInputElement {
  const element = document.querySelector<HTMLInputElement>('[data-testid="fm-permissions-mode"] input')
  if (!element) {
    throw new Error('mode input not found')
  }
  return element
}

function footerButton (key: string): HTMLButtonElement | undefined {
  return Array.from(document.querySelectorAll<HTMLButtonElement>('.basic-modal .v-btn')).find(button => button.textContent?.includes(key))
}

async function type (value: string): Promise<void> {
  input().value = value
  input().dispatchEvent(new Event('input'))
  await flushPromises()
}

describe('FmPermissionsModal', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(fmApi.fileMode).mockReset().mockResolvedValue('0644')
    vi.mocked(fmApi.changeMode).mockReset().mockResolvedValue(undefined)
  })

  it('starts with the current mode of the path as it is', async () => {
    const wrapper = await mountKit(FmPermissionsModal, { props: { item: script, accountId: 7 } })
    await flushPromises()

    expect(fmApi.fileMode).toHaveBeenCalledWith(7, 'site/run.sh')
    expect(input().value).toBe('0644')
    wrapper.unmount()
  })

  it('refuses a mode that is not 3 or 4 octal digits', async () => {
    const wrapper = await mountKit(FmPermissionsModal, { props: { item: script, accountId: 7 } })
    await flushPromises()

    await type('789')
    expect(footerButton('button.submit')?.disabled).toBe(true)
    expect(document.body.textContent).toContain('message.fileManager.permissions.invalid')

    await type('755')
    expect(footerButton('button.submit')?.disabled).toBe(false)
    wrapper.unmount()
  })

  it('sends the mode and closes on success', async () => {
    const wrapper = await mountKit(FmPermissionsModal, { props: { item: script, accountId: 7 } })
    await flushPromises()
    await type('600')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(fmApi.changeMode).toHaveBeenCalledWith(7, 'site/run.sh', '600')
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('stays open and shows the refusal on an error', async () => {
    vi.mocked(fmApi.changeMode).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'The path is outside the home.' } } })
    const alert = vi.spyOn(useAlertsStore(), 'addAlert')
    const wrapper = await mountKit(FmPermissionsModal, { props: { item: script, accountId: 7 } })
    await flushPromises()
    await type('600')

    footerButton('button.submit')?.click()
    await flushPromises()

    expect(alert).toHaveBeenCalledWith({ success: false, errorMessage: 'The path is outside the home.' })
    expect(wrapper.emitted('close')).toBeUndefined()
    wrapper.unmount()
  })
})

import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { confirmPassword } from '@/entities/project/ui/secrets/secret.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import * as api from './backup-key.api'
import { EARLIER_FINGERPRINT, FINGERPRINT, RECOVERY_FILE } from './backup-key.fixtures'
import { byTestId, click, refusal, type } from './backup-key.test-kit'
import BackupKeyExportModal from './BackupKeyExportModal.vue'

vi.mock(import('./backup-key.api'), async importOriginal => ({
  exportBackupKey: vi.fn(),
  exportCodeRefusal: (await importOriginal()).exportCodeRefusal,
}))

vi.mock('@/entities/project/ui/secrets/secret.api', () => ({
  confirmPassword: vi.fn(),
  apiErrorStatus: (error: unknown) => (error as { response?: { status?: number } })?.response?.status,
}))

const KEY = RECOVERY_FILE.current.key

async function mountModal (open = true) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(BackupKeyExportModal, { global: { plugins: [pinia] }, props: { modelValue: open } })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

describe('BackupKeyExportModal', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('asks for nothing while it is closed', async () => {
    const { wrapper } = await mountModal(false)

    expect(api.exportBackupKey).not.toHaveBeenCalled()
    expect(byTestId('backup-key-export-modal')).toBeNull()
    wrapper.unmount()
  })

  it('shows the fingerprint and keeps the key masked until Show', async () => {
    vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
    const { wrapper } = await mountModal()

    expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe(FINGERPRINT)
    expect(byTestId('backup-key-export-key')!.textContent).not.toContain(KEY)
    expect(document.body.textContent).not.toContain(KEY)
    expect(byTestId('backup-key-export-toggle')!.textContent).toContain('Show')

    await click('backup-key-export-toggle')
    expect(byTestId('backup-key-export-key')!.textContent).toBe(KEY)
    expect(byTestId('backup-key-export-toggle')!.textContent).toContain('Hide')

    await click('backup-key-export-toggle')
    expect(document.body.textContent).not.toContain(KEY)
    wrapper.unmount()
  })

  it('says the recovery file arrived once, and only when it did', async () => {
    vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
    const { wrapper } = await mountModal()
    expect(wrapper.emitted('exported')).toHaveLength(1)
    wrapper.unmount()

    vi.mocked(api.exportBackupKey).mockRejectedValue(refusal(423, 'Confirm your password.'))
    const locked = await mountModal()
    expect(locked.wrapper.emitted('exported')).toBeUndefined()
    locked.wrapper.unmount()

    vi.mocked(api.exportBackupKey).mockRejectedValue(refusal(429, 'Too many attempts.'))
    const refused = await mountModal()
    expect(refused.wrapper.emitted('exported')).toBeUndefined()
    refused.wrapper.unmount()
  })

  it('says how many earlier keys the file holds and never shows them', async () => {
    vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
    const { wrapper } = await mountModal()

    expect(byTestId('backup-key-export-earlier')!.textContent).toContain('The file also holds 1 earlier key.')
    await click('backup-key-export-toggle')
    expect(document.body.textContent).not.toContain(RECOVERY_FILE.earlier[0]!.key)
    expect(document.body.textContent).not.toContain(EARLIER_FINGERPRINT)
    wrapper.unmount()
  })

  it('asks for the password after a 423, then exports again', async () => {
    vi.mocked(api.exportBackupKey).mockRejectedValueOnce(refusal(423, 'Password confirmation required.')).mockResolvedValueOnce(RECOVERY_FILE)
    vi.mocked(confirmPassword).mockResolvedValue()
    const { wrapper, alerts } = await mountModal()

    expect(byTestId('password-confirm-modal')).not.toBeNull()
    expect(byTestId('backup-key-export-modal')).toBeNull()
    expect(alerts.activeAlerts).toHaveLength(0)

    await type('password-confirm-modal', 'input', 'Secret-Password1!')
    await click('password-confirm-submit')

    expect(confirmPassword).toHaveBeenCalledWith('Secret-Password1!')
    expect(api.exportBackupKey).toHaveBeenCalledTimes(2)
    expect(byTestId('password-confirm-modal')).toBeNull()
    expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe(FINGERPRINT)
    wrapper.unmount()
  })

  it('asks an owner with two-factor authentication for the code after the password, then exports with it', async () => {
    const required = refusal(422, 'Enter the code.', undefined, { code: ['Enter the code.'] })
    vi.mocked(api.exportBackupKey)
      .mockRejectedValueOnce(refusal(423, 'Password confirmation required.'))
      .mockRejectedValueOnce(required)
      .mockResolvedValueOnce(RECOVERY_FILE)
    vi.mocked(confirmPassword).mockResolvedValue()
    const { wrapper, alerts } = await mountModal()

    await type('password-confirm-modal', 'input', 'Secret-Password1!')
    await click('password-confirm-submit')

    // The first ask names no error: no code was sent yet.
    expect(byTestId('backup-key-export-code-modal')).not.toBeNull()
    expect(byTestId('backup-key-export-code-modal')!.textContent).not.toContain('Enter the code.')
    expect(byTestId('backup-key-export-code-submit')!.hasAttribute('disabled')).toBe(true)
    expect(alerts.activeAlerts).toHaveLength(0)

    await type('backup-key-export-code', 'input', ' 123456 ')
    await click('backup-key-export-code-submit')

    expect(api.exportBackupKey).toHaveBeenLastCalledWith('123456')
    expect(api.exportBackupKey).toHaveBeenCalledTimes(3)
    expect(byTestId('backup-key-export-code-modal')).toBeNull()
    expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe(FINGERPRINT)
    expect(wrapper.emitted('exported')).toHaveLength(1)
    wrapper.unmount()
  })

  it('shows a refused code under the field and lets the owner try again', async () => {
    vi.mocked(api.exportBackupKey)
      .mockRejectedValueOnce(refusal(422, 'Enter the code.', undefined, { code: ['Enter the code.'] }))
      .mockRejectedValueOnce(refusal(422, 'The entered code is invalid.', undefined, { code: ['The entered code is invalid.'] }))
      .mockResolvedValueOnce(RECOVERY_FILE)
    const { wrapper } = await mountModal()

    await type('backup-key-export-code', 'input', '000000')
    await click('backup-key-export-code-submit')
    expect(byTestId('backup-key-export-code-modal')!.textContent).toContain('The entered code is invalid.')
    expect(wrapper.emitted('exported')).toBeUndefined()

    await type('backup-key-export-code', 'input', '654321')
    await click('backup-key-export-code-submit')
    expect(api.exportBackupKey).toHaveBeenLastCalledWith('654321')
    expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe(FINGERPRINT)
    wrapper.unmount()
  })

  it('closes without a key when the code prompt is cancelled', async () => {
    vi.mocked(api.exportBackupKey).mockRejectedValue(refusal(422, 'Enter the code.', undefined, { code: ['Enter the code.'] }))
    const { wrapper } = await mountModal()

    await click('backup-key-export-code-cancel')

    expect(wrapper.emitted('update:modelValue')![0]).toEqual([false])
    expect(api.exportBackupKey).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('closes without a key when the password prompt is cancelled', async () => {
    vi.mocked(api.exportBackupKey).mockRejectedValue(refusal(423, 'Password confirmation required.'))
    const { wrapper } = await mountModal()

    await click('password-confirm-cancel')

    expect(wrapper.emitted('update:modelValue')![0]).toEqual([false])
    expect(api.exportBackupKey).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('shows any other refusal as a toast and closes', async () => {
    vi.mocked(api.exportBackupKey).mockRejectedValue(refusal(429, 'Too many attempts. Try again in a minute.'))
    const { wrapper, alerts } = await mountModal()

    expect(alerts.activeAlerts[0]).toMatchObject({ success: false, errorMessage: 'Too many attempts. Try again in a minute.' })
    expect(wrapper.emitted('update:modelValue')![0]).toEqual([false])
    expect(byTestId('password-confirm-modal')).toBeNull()
    wrapper.unmount()
  })

  it('saves the whole answer as a JSON file named after the fingerprint', async () => {
    vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
    let blob: Blob | undefined
    vi.stubGlobal('URL', {
      createObjectURL: (value: Blob) => {
        blob = value
        return 'blob:recovery'
      },
      revokeObjectURL: vi.fn(),
    })
    const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    const { wrapper } = await mountModal()

    await click('backup-key-export-download')

    expect(clicked).toHaveBeenCalledTimes(1)
    expect((clicked.mock.contexts[0] as HTMLAnchorElement).download).toBe(`panelalpha-backup-key-${FINGERPRINT}.json`)
    expect(JSON.parse(await blob!.text())).toEqual(RECOVERY_FILE)
    wrapper.unmount()
  })

  it('keeps the key in no browser storage', async () => {
    vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
    const { wrapper } = await mountModal()
    await click('backup-key-export-toggle')

    expect(JSON.stringify({ ...localStorage })).not.toContain(KEY)
    expect(JSON.stringify({ ...sessionStorage })).not.toContain(KEY)
    expect(location.href).not.toContain(KEY)
    wrapper.unmount()
  })

  it('forgets the key when it closes, and asks again when it opens', async () => {
    vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
    const { wrapper } = await mountModal()
    await click('backup-key-export-toggle')
    expect(document.body.textContent).toContain(KEY)

    await click('backup-key-export-close')
    expect(wrapper.emitted('update:modelValue')![0]).toEqual([false])
    await wrapper.setProps({ modelValue: false })
    await flushPromises()
    expect(document.body.textContent).not.toContain(KEY)

    await wrapper.setProps({ modelValue: true })
    await flushPromises()
    expect(api.exportBackupKey).toHaveBeenCalledTimes(2)
    // Masked again.
    expect(document.body.textContent).not.toContain(KEY)
    wrapper.unmount()
  })

  it('drops an answer that arrives after it was closed', async () => {
    let answer!: (file: api.BackupKeyRecoveryFile) => void
    vi.mocked(api.exportBackupKey)
      .mockReturnValueOnce(new Promise(resolve => {
        answer = resolve
      }))
      .mockReturnValue(new Promise(() => {}))
    const { wrapper } = await mountModal()
    expect(byTestId('backup-key-export-loading')).not.toBeNull()

    await wrapper.setProps({ modelValue: false })
    answer(RECOVERY_FILE)
    await flushPromises()
    await wrapper.setProps({ modelValue: true })
    await flushPromises()

    expect(byTestId('backup-key-export-fingerprint')).toBeNull()
    expect(byTestId('backup-key-export-loading')).not.toBeNull()
    wrapper.unmount()
  })
})

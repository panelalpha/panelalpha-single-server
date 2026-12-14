import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import * as api from './backup-key.api'
import { EARLIER_FINGERPRINT, FINGERPRINT, RECOVERY_FILE, status } from './backup-key.fixtures'
import { byTestId, click, q, refusal, type } from './backup-key.test-kit'
import BackupKeyImportModal from './BackupKeyImportModal.vue'

vi.mock('./backup-key.api', () => ({
  importBackupKey: vi.fn(),
}))

const KEY = RECOVERY_FILE.current.key

function imported (role: api.BackupKeyImportRole, engines: api.BackupKeyImported['engines'] = [], fingerprint = FINGERPRINT): api.BackupKeyImportResult {
  return { status: status('active'), imported: { fingerprint, role, added: role === 'held' ? [] : [fingerprint], engines } }
}

async function mountModal () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(BackupKeyImportModal, { global: { plugins: [pinia] }, props: { modelValue: true } })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

const textarea = () => q<HTMLTextAreaElement>('[data-testid="backup-key-import-modal"] textarea')!

async function paste (value: string): Promise<void> {
  await type('backup-key-import-modal', 'textarea', value)
}

describe('BackupKeyImportModal', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('asks for the key or the recovery file, by paste or by file', async () => {
    const { wrapper } = await mountModal()

    expect(byTestId('backup-key-import-modal')!.textContent).toContain('Paste the key (44 characters) or the full content of a recovery file')
    expect(textarea()).not.toBeNull()
    expect(byTestId<HTMLInputElement>('backup-key-import-file')!.accept).toBe('.json,application/json')
    expect(byTestId('backup-key-import-choose')!.textContent).toContain('Choose Recovery File')
    wrapper.unmount()
  })

  it('sends nothing for an empty field', async () => {
    const { wrapper } = await mountModal()

    await paste(' '.repeat(3))
    await click('backup-key-import-confirm')

    expect(api.importBackupKey).not.toHaveBeenCalled()
    expect(byTestId('backup-key-import-modal')!.textContent).toContain('Paste the key or the content of the recovery file.')
    wrapper.unmount()
  })

  it('imports the pasted key trimmed, hands the status over, and says it became the key of the panel', async () => {
    vi.mocked(api.importBackupKey).mockResolvedValue(imported('current'))
    const { wrapper, alerts } = await mountModal()

    await paste(`  ${KEY}\n`)
    await click('backup-key-import-confirm')

    expect(api.importBackupKey).toHaveBeenCalledWith(KEY)
    expect(wrapper.emitted('imported')![0]).toEqual([status('active')])
    expect(alerts.activeAlerts[0]).toMatchObject({
      success: true,
      successMessage: `The key ${FINGERPRINT} is now the backup key of the panel. The server did not have it yet. The panel sends it to the server.`,
    })
    expect(alerts.activeAlerts[0]!.successMessage).not.toContain(KEY)
    expect(wrapper.emitted('update:modelValue')![0]).toEqual([false])
    wrapper.unmount()
  })

  it('says a key was kept as an earlier one and that the server held it', async () => {
    vi.mocked(api.importBackupKey).mockResolvedValue(imported('earlier', [{ engine_id: 1, role: 'earlier' }], EARLIER_FINGERPRINT))
    const { wrapper, alerts } = await mountModal()

    await paste(KEY)
    await click('backup-key-import-confirm')

    expect(alerts.activeAlerts[0]!.successMessage).toBe(`The key ${EARLIER_FINGERPRINT} is kept as an earlier key, so older backups can still be restored. The server already had it.`)
    wrapper.unmount()
  })

  it('says the panel already had the key', async () => {
    vi.mocked(api.importBackupKey).mockResolvedValue(imported('held', [{ engine_id: 1, role: 'current' }]))
    const { wrapper, alerts } = await mountModal()

    await paste(KEY)
    await click('backup-key-import-confirm')

    expect(alerts.activeAlerts[0]!.successMessage).toBe(`The panel already had the key ${FINGERPRINT}.`)
    wrapper.unmount()
  })

  it('shows a refusal in the dialog and stays open with the text', async () => {
    vi.mocked(api.importBackupKey).mockRejectedValue(refusal(422, 'This is not a backup key.', 'backup_key_invalid', { key: ['This is not a backup key.'] }))
    const { wrapper, alerts } = await mountModal()

    await paste('nonsense')
    await click('backup-key-import-confirm')

    expect(byTestId('backup-key-import-error')!.textContent).toContain('This is not a backup key.')
    expect(alerts.activeAlerts).toHaveLength(0)
    expect(wrapper.emitted('imported')).toBeUndefined()
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
    expect(textarea().value).toBe('nonsense')

    // Typing again clears the refusal.
    await paste('nonsense2')
    expect(byTestId('backup-key-import-error')).toBeNull()
    wrapper.unmount()
  })

  it('shows the refusal of a demo panel', async () => {
    vi.mocked(api.importBackupKey).mockRejectedValue(refusal(403, 'This action is not available in the demo.'))
    const { wrapper } = await mountModal()

    await paste(KEY)
    await click('backup-key-import-confirm')

    expect(byTestId('backup-key-import-error')!.textContent).toContain('This action is not available in the demo.')
    wrapper.unmount()
  })

  it('reads a chosen recovery file into the field', async () => {
    vi.mocked(api.importBackupKey).mockResolvedValue(imported('current'))
    const { wrapper } = await mountModal()
    const text = JSON.stringify(RECOVERY_FILE)
    const input = byTestId<HTMLInputElement>('backup-key-import-file')!
    Object.defineProperty(input, 'files', { configurable: true, value: [new File([text], 'panelalpha-backup-key.json', { type: 'application/json' })] })

    input.dispatchEvent(new Event('change'))
    await flushPromises()
    expect(textarea().value).toBe(text)

    await click('backup-key-import-confirm')
    expect(api.importBackupKey).toHaveBeenCalledWith(text)
    wrapper.unmount()
  })

  it('refuses a file that is far too large to be a recovery file', async () => {
    const { wrapper } = await mountModal()
    const input = byTestId<HTMLInputElement>('backup-key-import-file')!
    Object.defineProperty(input, 'files', { configurable: true, value: [new File(['x'.repeat(300 * 1024)], 'big.json')] })

    input.dispatchEvent(new Event('change'))
    await flushPromises()

    expect(byTestId('backup-key-import-error')!.textContent).toContain('The file could not be read.')
    expect(textarea().value).toBe('')
    wrapper.unmount()
  })

  it('forgets the pasted text when it closes', async () => {
    const { wrapper } = await mountModal()
    await paste(KEY)

    await click('backup-key-import-cancel')
    expect(wrapper.emitted('update:modelValue')![0]).toEqual([false])
    await wrapper.setProps({ modelValue: false })
    await wrapper.setProps({ modelValue: true })
    await flushPromises()

    expect(textarea().value).toBe('')
    expect(api.importBackupKey).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})

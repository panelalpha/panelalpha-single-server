import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { mountKit } from '@/test/mount-kit'
import * as api from './backup-key.api'
import { EARLIER_FINGERPRINT, FINGERPRINT, status } from './backup-key.fixtures'
import { byTestId, click, refusal } from './backup-key.test-kit'
import BackupKeyManageModal from './BackupKeyManageModal.vue'
import BackupKeySection from './BackupKeySection.vue'

vi.mock(import('./backup-key.api'), async importOriginal => ({
  exportCodeRefusal: (await importOriginal()).exportCodeRefusal,
  getBackupKey: vi.fn(),
  enableBackupKey: vi.fn(),
  rotateBackupKey: vi.fn(),
  syncBackupKey: vi.fn(),
  importBackupKey: vi.fn(),
  removeBackupKey: vi.fn(),
  exportBackupKey: vi.fn(),
  getBackupKeyUsage: vi.fn(),
}))

vi.mock('@/entities/project/ui/secrets/secret.api', () => ({
  confirmPassword: vi.fn(),
  apiErrorStatus: (error: unknown) => (error as { response?: { status?: number } })?.response?.status,
}))

async function mountRow (answer?: api.BackupKeyStatus) {
  if (answer) {
    vi.mocked(api.getBackupKey).mockResolvedValue(answer)
  }
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(BackupKeySection, { global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

async function openManage (wrapper: Awaited<ReturnType<typeof mountRow>>): Promise<HTMLElement> {
  await wrapper.get('[data-testid="backup-key-manage"]').trigger('click')
  await flushPromises()
  return byTestId('backup-key-manage-modal')!
}

describe('BackupKeySection', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('shows skeletons while the status loads', async () => {
    vi.mocked(api.getBackupKey).mockReturnValue(new Promise(() => {}))
    const wrapper = await mountRow()

    expect(wrapper.findAll('.v-skeleton-loader')).toHaveLength(2)
    expect(wrapper.find('[data-testid="backup-key-status"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="backup-key-manage"]').exists()).toBe(false)
  })

  it('is one short section: the title with its help, one line, the status and Manage', async () => {
    const wrapper = await mountRow(status('off'))

    expect(wrapper.get('.heading--text').text()).toBe('Backup Key')
    expect(wrapper.get('.heading--text [data-testid="backup-key-help"] .v-icon').exists()).toBe(true)
    expect(wrapper.get('[data-testid="backup-key-summary"]').text()).toBe('Protects the passwords and other secrets in your backups.')
    expect(wrapper.get('[data-testid="backup-key-status"]').text()).toBe('Not enabled')
    expect(wrapper.get('[data-testid="backup-key-manage"]').text()).toBe('button.manage')
    expect(wrapper.find('[data-testid="backup-key-attention"]').exists()).toBe(false)
    // None of the long texts or actions is on the row itself.
    expect(wrapper.text()).not.toContain('The files and databases in a backup are not encrypted.')
    expect(wrapper.find('[data-testid="backup-key-enable"]').exists()).toBe(false)
  })

  it('explains the key in the help tooltip', async () => {
    const wrapper = await mountRow(status('off'))

    await wrapper.get('[data-testid="backup-key-help"] .v-icon').trigger('mouseenter')
    await new Promise(resolve => setTimeout(resolve, 250))
    await nextTick()
    const tooltip = document.body.querySelector('.v-tooltip')!.textContent!
    expect(tooltip).toContain('The key protects the passwords and other secrets saved with each backup')
    expect(tooltip).toContain('The files and databases in a backup are not encrypted.')
    expect(tooltip).toContain('Export the recovery file and keep it outside the panel')
  })

  it.each([
    ['active', status('active'), `Fingerprint: ${FINGERPRINT}`],
    ['waiting', status('waiting'), 'Waiting for the PanelAlpha Engine update'],
    ['unreadable', status('unreadable'), 'Unreadable'],
  ] as const)('says %s in a few words', async (_state, answer, text) => {
    const wrapper = await mountRow(answer)

    expect(wrapper.get('[data-testid="backup-key-status"]').text()).toBe(text)
  })

  it('names what needs the owner under the line: a recovery file never exported', async () => {
    const wrapper = await mountRow(status('active', { export_needed: true, warnings: ['export_needed'] }))

    const attention = wrapper.get('[data-testid="backup-key-attention"]')
    expect(attention.text()).toBe('Export the recovery file of the current key and keep it outside the panel.')
    expect(attention.classes()).toContain('text-warning')
  })

  it('Manage opens every action of the key in a dialog, on the status of the row, and Close closes it', async () => {
    const wrapper = await mountRow(status('active', { earlier: [{ fingerprint: EARLIER_FINGERPRINT, created_at: '2026-10-01T10:00:00Z' }], keys_held: 2 }))
    const dialog = await openManage(wrapper)

    expect(dialog.textContent).toContain('Backup Key')
    for (const id of ['backup-key-fingerprint', 'backup-key-export', 'backup-key-rotate', 'backup-key-sync', 'backup-key-import', `backup-key-remove-${EARLIER_FINGERPRINT}`]) {
      expect([id, dialog.querySelector(`[data-testid="${CSS.escape(id)}"]`) !== null]).toEqual([id, true])
    }
    expect(api.getBackupKey).toHaveBeenCalledTimes(1)

    await click('backup-key-manage-close')
    expect(wrapper.getComponent(BackupKeyManageModal).props('modelValue')).toBe(false)
  })

  it('offers Enable and Import in the dialog while no key is on', async () => {
    const wrapper = await mountRow(status('off'))
    const dialog = await openManage(wrapper)

    expect(dialog.querySelector('[data-testid="backup-key-enable"]')).not.toBeNull()
    expect(dialog.querySelector('[data-testid="backup-key-import"]')).not.toBeNull()
    expect(dialog.querySelector('[data-testid="backup-key-export"]')).toBeNull()
  })

  it('follows what the dialog did: the row reads the new status', async () => {
    vi.mocked(api.syncBackupKey).mockResolvedValue(status('active'))
    const wrapper = await mountRow(status('active', { engines: [status('active').engines[0]!].map(engine => ({ ...engine, status: 'out_of_sync' as const })) }))
    expect(wrapper.get('[data-testid="backup-key-attention"]').text()).toBe('The server and the panel do not have the same keys.')

    await openManage(wrapper)
    await click('backup-key-sync')

    expect(api.syncBackupKey).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="backup-key-attention"]').exists()).toBe(false)
  })

  it('a failed load: the row says so, and the dialog shows why with Retry, which fills the row too', async () => {
    vi.mocked(api.getBackupKey).mockRejectedValueOnce(refusal(502, 'The server could not be reached.'))
    const wrapper = await mountRow()
    expect(wrapper.get('[data-testid="backup-key-status"]').text()).toBe('Status not loaded')

    vi.mocked(api.getBackupKey).mockRejectedValueOnce(refusal(502, 'The server could not be reached.')).mockResolvedValueOnce(status('off'))
    const dialog = await openManage(wrapper)
    expect(dialog.querySelector('[data-testid="backup-key-error"]')!.textContent).toContain('The server could not be reached.')

    await click('backup-key-retry')

    expect(byTestId('backup-key-enable')).not.toBeNull()
    expect(wrapper.get('[data-testid="backup-key-status"]').text()).toBe('Not enabled')
  })
})

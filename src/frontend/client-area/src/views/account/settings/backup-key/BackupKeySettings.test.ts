import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import * as api from './backup-key.api'
import { EARLIER_FINGERPRINT, engine, FINGERPRINT, RECOVERY_FILE, status } from './backup-key.fixtures'
import { byTestId, click, refusal } from './backup-key.test-kit'
import BackupKeySettings from './BackupKeySettings.vue'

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

const EARLIER = [{ fingerprint: EARLIER_FINGERPRINT, created_at: '2026-10-01T10:00:00Z' }]
function usage (over: Partial<api.BackupKeyUsage> = {}): api.BackupKeyUsage {
  return {
    fingerprint: EARLIER_FINGERPRINT,
    backups: 0,
    backups_unknown: 0,
    templates: 0,
    stores: 0,
    stores_unread: 0,
    engines: 1,
    engines_not_counted: [],
    engines_unread: [],
    ...over,
  }
}
const NEEDED = { export_needed: true, warnings: ['export_needed'] }
const EXPORTED = { export_needed: false, exported_at: '2026-11-03T09:00:00Z', exported_by: 'owner' }
const NEEDED_TEXT = 'The current backup key has never been exported. If this panel is lost, backups protected with it cannot be restored on another server. Export the recovery file now and keep it outside the panel.'

async function mountTab (answer?: api.BackupKeyStatus) {
  if (answer) {
    vi.mocked(api.getBackupKey).mockResolvedValue(answer)
  }
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(BackupKeySettings, { global: { plugins: [pinia] } })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

async function acknowledge (): Promise<void> {
  document.querySelector<HTMLInputElement>('[data-testid="backup-key-confirm-check"] input')!.click()
  await flushPromises()
}

describe('BackupKeySettings', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('shows a skeleton while the status loads', async () => {
    vi.mocked(api.getBackupKey).mockReturnValue(new Promise(() => {}))
    const { wrapper } = await mountTab()

    expect(wrapper.find('[data-testid="backup-key-skeleton"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="backup-key-enable"]').exists()).toBe(false)
  })

  it('takes the status of the Backup key row without loading it, and hands every change back', async () => {
    vi.mocked(api.syncBackupKey).mockResolvedValue(status('active', EXPORTED))
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper = await mountKit(BackupKeySettings, { props: { status: status('active') }, global: { plugins: [pinia] } })
    await flushPromises()

    expect(api.getBackupKey).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe(FINGERPRINT)

    await wrapper.get('[data-testid="backup-key-sync"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('update:status')).toEqual([[status('active', EXPORTED)]])
  })

  it('shows a failed load with Retry, and loads again', async () => {
    vi.mocked(api.getBackupKey).mockRejectedValueOnce(refusal(502, 'The server could not be reached.')).mockResolvedValueOnce(status('off'))
    const { wrapper } = await mountTab()

    expect(wrapper.get('[data-testid="backup-key-error"]').text()).toContain('The server could not be reached.')
    await wrapper.get('[data-testid="backup-key-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="backup-key-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="backup-key-enable"]').exists()).toBe(true)
  })

  describe('off', () => {
    it('offers only Enable and Import (what the key protects is the tooltip of the Backup key row)', async () => {
      const { wrapper } = await mountTab(status('off'))

      expect(wrapper.find('[data-testid="backup-key-about"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="backup-key-enable"]').text()).toBe('Enable Backup Key')
      expect(wrapper.find('[data-testid="backup-key-import"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="backup-key-export"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-rotate"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-sync"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-engine-outdated"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="backup-key-no-disable"]').text()).toContain('Once turned on, the backup key cannot be turned off')
    })

    it('says protection starts after the Engine update, and still lets the key be enabled', async () => {
      const { wrapper } = await mountTab(status('off', { engines: [engine({ supported: false, status: 'outdated', fingerprint: null })], engines_waiting: [1] }))

      expect(wrapper.get('[data-testid="backup-key-engine-outdated"]').text()).toContain('2.5.0 or later')
      expect(wrapper.get('[data-testid="backup-key-enable"]').attributes('disabled')).toBeUndefined()
    })

    it('enables the key after the acknowledgement and goes straight to the recovery file', async () => {
      vi.mocked(api.enableBackupKey).mockResolvedValue(status('active'))
      vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
      const { wrapper, alerts } = await mountTab(status('off'))
      vi.mocked(api.getBackupKey).mockResolvedValue(status('active', EXPORTED))

      await wrapper.get('[data-testid="backup-key-enable"]').trigger('click')
      await flushPromises()
      const text = byTestId('backup-key-enable-modal')!.textContent!
      expect(text).toContain('The files and databases in a backup are not encrypted.')
      expect(text).toContain('You cannot turn it off afterwards, only rotate it.')
      expect(text).toContain('Keep it safe, outside the panel.')

      expect(byTestId('backup-key-confirm')!.hasAttribute('disabled')).toBe(true)
      await click('backup-key-confirm')
      expect(api.enableBackupKey).not.toHaveBeenCalled()

      await acknowledge()
      await click('backup-key-confirm')

      expect(api.enableBackupKey).toHaveBeenCalledTimes(1)
      expect(alerts.activeAlerts[0]).toMatchObject({ success: true, successMessage: 'The backup key is on.' })
      expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe(FINGERPRINT)
      expect(api.exportBackupKey).toHaveBeenCalledTimes(1)
      expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe(FINGERPRINT)
      // The recovery file arrived: the status is read again.
      expect(api.getBackupKey).toHaveBeenCalledTimes(2)
      expect(wrapper.find('[data-testid="backup-key-exported"]').exists()).toBe(true)
    })

    it('shows a refusal of Enable in the dialog and exports nothing', async () => {
      vi.mocked(api.enableBackupKey).mockRejectedValue(refusal(409, 'A backup key already exists. Rotate it to start using a new one.', 'backup_key_already_enabled'))
      const { wrapper } = await mountTab(status('off'))

      await wrapper.get('[data-testid="backup-key-enable"]').trigger('click')
      await flushPromises()
      await acknowledge()
      await click('backup-key-confirm')

      expect(byTestId('backup-key-confirm-error')!.textContent).toContain('A backup key already exists.')
      expect(api.exportBackupKey).not.toHaveBeenCalled()
      expect(wrapper.find('[data-testid="backup-key-enable"]').exists()).toBe(true)
    })
  })

  describe('waiting', () => {
    it('says the server gets the key after its update and still offers the recovery file', async () => {
      const { wrapper } = await mountTab(status('waiting'))

      expect(wrapper.get('[data-testid="backup-key-waiting"]').text()).toContain('too old to use it')
      expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe(FINGERPRINT)
      expect(wrapper.find('[data-testid="backup-key-export"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="backup-key-enable"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-server"]').exists()).toBe(false)
    })
  })

  describe('active', () => {
    it('shows the fingerprint, the date and a server in sync, with every action', async () => {
      const { wrapper } = await mountTab(status('active'))

      const fingerprint = wrapper.get('[data-testid="backup-key-fingerprint"]')
      expect(fingerprint.text()).toBe(FINGERPRINT)
      expect(fingerprint.classes()).toContain('backup-key-mono')
      expect(wrapper.get('[data-testid="backup-key-created"]').text()).toMatch(/2026/)
      expect(wrapper.get('[data-testid="backup-key-server"]').text()).toContain('In sync')
      for (const action of ['export', 'rotate', 'sync', 'import']) {
        expect(wrapper.find(`[data-testid="backup-key-${action}"]`).exists()).toBe(true)
      }
      expect(wrapper.find('[data-testid="backup-key-enable"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-earlier"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-unknown-keys"]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain('Disable')
    })

    it('warns about a server that is out of sync', async () => {
      const { wrapper } = await mountTab(status('active', { engines: [engine({ status: 'out_of_sync', missing_keys: [FINGERPRINT] })], warnings: ['engines_out_of_sync'] }))

      const server = wrapper.get('[data-testid="backup-key-server"]')
      expect(server.classes()).toContain('app-message--warning')
      expect(server.text()).toContain('Out of sync')
    })

    it('says a server that cannot read its keys is being fixed', async () => {
      const { wrapper } = await mountTab(status('active', { engines: [engine({ status: 'unreadable', unreadable: true })] }))

      expect(wrapper.get('[data-testid="backup-key-server"]').text()).toContain('This is being fixed automatically.')
    })

    it('shows what the server answered when the sync failed', async () => {
      const { wrapper } = await mountTab(status('active', { engines: [engine({ status: 'error', error_code: 'unreachable', error: 'The server could not be reached. The key is sent again at the next check.' })] }))

      const server = wrapper.get('[data-testid="backup-key-server"]')
      expect(server.classes()).toContain('app-message--error')
      expect(server.text()).toContain('The server could not be reached. The key is sent again at the next check.')
    })

    it('says to import a key the server holds and the panel does not', async () => {
      const { wrapper } = await mountTab(status('active', { engines: [engine({ status: 'out_of_sync', unknown_keys: ['ffee00112233ddcc'] })], warnings: ['engines_out_of_sync', 'unknown_keys'] }))

      const warning = wrapper.get('[data-testid="backup-key-unknown-keys"]').text()
      expect(warning).toContain('ffee00112233ddcc')
      expect(warning).toContain('import that key')
    })

    it('synchronises, shows the new status and says so', async () => {
      vi.mocked(api.syncBackupKey).mockResolvedValue(status('active'))
      const { wrapper, alerts } = await mountTab(status('active', { engines: [engine({ status: 'out_of_sync' })] }))

      await wrapper.get('[data-testid="backup-key-sync"]').trigger('click')
      await flushPromises()

      expect(api.syncBackupKey).toHaveBeenCalledTimes(1)
      expect(wrapper.get('[data-testid="backup-key-server"]').text()).toContain('In sync')
      expect(alerts.activeAlerts[0]).toMatchObject({ success: true })
    })

    it('shows the refusal of a demo panel as a toast and keeps the status', async () => {
      vi.mocked(api.syncBackupKey).mockRejectedValue(refusal(403, 'This action is not available in the demo.'))
      const { wrapper, alerts } = await mountTab(status('active'))

      await wrapper.get('[data-testid="backup-key-sync"]').trigger('click')
      await flushPromises()

      expect(alerts.activeAlerts[0]).toMatchObject({ success: false, errorMessage: 'This action is not available in the demo.' })
      expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe(FINGERPRINT)
    })

    it('rotates after the acknowledgement, keeps the old key as an earlier one and offers the new recovery file', async () => {
      const rotated = status('active', { fingerprint: 'ffffeeeeddddcccc', earlier: [{ fingerprint: FINGERPRINT, created_at: '2026-11-02T10:00:00Z' }], keys_held: 2, export_needed: true, warnings: ['export_needed'] })
      vi.mocked(api.rotateBackupKey).mockResolvedValue(rotated)
      vi.mocked(api.exportBackupKey).mockResolvedValue({ ...RECOVERY_FILE, current: { ...RECOVERY_FILE.current, fingerprint: 'ffffeeeeddddcccc' } })
      const { wrapper } = await mountTab(status('active', EXPORTED))
      vi.mocked(api.getBackupKey).mockResolvedValue({ ...rotated, ...EXPORTED, warnings: [] })

      await wrapper.get('[data-testid="backup-key-rotate"]').trigger('click')
      await flushPromises()
      const text = byTestId('backup-key-rotate-modal')!.textContent!
      expect(text).toContain('uses it for new backups')
      expect(text).toContain('The old key is kept as an earlier key')
      expect(text).toContain('Export a new recovery file')
      await acknowledge()
      await click('backup-key-confirm')

      expect(api.rotateBackupKey).toHaveBeenCalledTimes(1)
      expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe('ffffeeeeddddcccc')
      expect(wrapper.get('[data-testid="backup-key-earlier"]').text()).toContain(FINGERPRINT)
      expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe('ffffeeeeddddcccc')
    })

    it('does not offer a rotation when the panel keeps as many keys as a server holds', async () => {
      const { wrapper } = await mountTab(status('active', { keys_held: 16, max_keys: 16 }))

      expect(wrapper.get('[data-testid="backup-key-rotate"]').attributes('disabled')).toBeDefined()
      expect(wrapper.get('[data-testid="backup-key-rotate-full"]').text()).toContain('already keeps 16 backup keys')
    })

    it('has no hint while a rotation is possible', async () => {
      const { wrapper } = await mountTab(status('active'))

      expect(wrapper.get('[data-testid="backup-key-rotate"]').attributes('disabled')).toBeUndefined()
      expect(wrapper.find('[data-testid="backup-key-rotate-full"]').exists()).toBe(false)
    })

    it('lists the earlier keys, and removes one only after a strong confirmation', async () => {
      vi.mocked(api.removeBackupKey).mockResolvedValue(status('active'))
      vi.mocked(api.getBackupKeyUsage).mockResolvedValue(usage())
      const { wrapper, alerts } = await mountTab(status('active', { earlier: EARLIER, keys_held: 2 }))

      const row = wrapper.get('[data-testid="backup-key-earlier"]')
      expect(row.text()).toContain(EARLIER_FINGERPRINT)
      expect(row.text()).toMatch(/Created .*2026/)

      await wrapper.get(`[data-testid="backup-key-remove-${EARLIER_FINGERPRINT}"]`).trigger('click')
      await flushPromises()
      const text = byTestId('backup-key-remove-modal')!.textContent!
      expect(text).toContain(EARLIER_FINGERPRINT)
      expect(text).toContain('can no longer be restored on another server')
      expect(byTestId('backup-key-remove-safe')!.textContent).toContain('Remove an earlier key only when you no longer keep any backup made before the rotation')
      expect(byTestId('backup-key-remove-safe')!.textContent).toContain('The server cannot tell the panel whether a key is still in use.')
      expect(byTestId('backup-key-confirm')!.hasAttribute('disabled')).toBe(true)

      await acknowledge()
      await click('backup-key-confirm')

      expect(api.removeBackupKey).toHaveBeenCalledWith(EARLIER_FINGERPRINT)
      expect(alerts.activeAlerts[0]).toMatchObject({ success: true, successMessage: 'The earlier key was removed.' })
      expect(wrapper.find('[data-testid="backup-key-earlier"]').exists()).toBe(false)
      // A removal makes no new key: no recovery file follows.
      expect(api.exportBackupKey).not.toHaveBeenCalled()
    })

    it('counts on the server what still needs the key when the removal opens', async () => {
      vi.mocked(api.getBackupKeyUsage).mockResolvedValue(usage({ backups: 3, backups_unknown: 2 }))
      const { wrapper } = await mountTab(status('active', { earlier: EARLIER, keys_held: 2 }))
      expect(api.getBackupKeyUsage).not.toHaveBeenCalled()

      await wrapper.get(`[data-testid="backup-key-remove-${EARLIER_FINGERPRINT}"]`).trigger('click')
      await flushPromises()

      expect(api.getBackupKeyUsage).toHaveBeenCalledWith(EARLIER_FINGERPRINT)
      expect(byTestId('backup-key-remove-usage')!.dataset.state).toBe('done')
      expect(byTestId('backup-key-remove-usage-used')!.textContent).toContain('3 backups are protected with it')
      expect(byTestId('backup-key-remove-usage-unknown')!.textContent).toContain('2 backups were made before the server recorded')
      expect(byTestId('backup-key-remove-usage-none')).toBeNull()
      expect(byTestId('backup-key-remove-usage-unread')).toBeNull()
      expect(byTestId('backup-key-remove-usage-not-counted')).toBeNull()
    })

    it('says what it could not count, and does not stop the removal when it cannot count at all', async () => {
      vi.mocked(api.getBackupKeyUsage).mockResolvedValueOnce(usage({ engines_unread: [1] })).mockRejectedValueOnce(refusal(500, 'Server Error'))
      const { wrapper } = await mountTab(status('active', { earlier: EARLIER, keys_held: 2 }))

      await wrapper.get(`[data-testid="backup-key-remove-${EARLIER_FINGERPRINT}"]`).trigger('click')
      await flushPromises()
      expect(byTestId('backup-key-remove-usage-none')!.textContent).toContain('No backup on the server needs this key.')
      expect(byTestId('backup-key-remove-usage-unread')!.textContent).toContain('The server did not answer')
      await click('backup-key-confirm-cancel')

      await wrapper.get(`[data-testid="backup-key-remove-${EARLIER_FINGERPRINT}"]`).trigger('click')
      await flushPromises()
      expect(byTestId('backup-key-remove-usage')!.dataset.state).toBe('failed')
      expect(byTestId('backup-key-remove-usage')!.textContent).toContain('could not count')
      expect(byTestId('backup-key-confirm-check')).not.toBeNull()
    })

    it('opens the recovery file on Export', async () => {
      vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
      const { wrapper } = await mountTab(status('active'))
      expect(api.exportBackupKey).not.toHaveBeenCalled()

      await wrapper.get('[data-testid="backup-key-export"]').trigger('click')
      await flushPromises()

      expect(api.exportBackupKey).toHaveBeenCalledTimes(1)
      expect(byTestId('backup-key-export-modal')).not.toBeNull()
      // The tab itself never holds the key.
      expect(wrapper.html()).not.toContain(RECOVERY_FILE.current.key)
    })
  })

  describe('recovery file reminder', () => {
    it('warns at the top of the tab while the current key was never exported, with the export in it', async () => {
      vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
      const { wrapper } = await mountTab(status('active', NEEDED))

      const warning = wrapper.get('[data-testid="backup-key-export-needed"]')
      expect(warning.classes()).toContain('app-message--warning')
      expect(warning.text()).toContain(NEEDED_TEXT)
      // Above everything else the tab says.
      const html = wrapper.html()
      expect(html.indexOf('backup-key-export-needed')).toBeLessThan(html.indexOf('backup-key-fingerprint'))
      expect(wrapper.find('[data-testid="backup-key-exported"]').exists()).toBe(false)

      await wrapper.get('[data-testid="backup-key-export-needed-action"]').trigger('click')
      await flushPromises()

      expect(api.exportBackupKey).toHaveBeenCalledTimes(1)
      expect(byTestId('backup-key-export-modal')).not.toBeNull()
    })

    it('warns as well while the server waits for its update', async () => {
      const { wrapper } = await mountTab(status('waiting', NEEDED))

      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(true)
    })

    it.each(['off', 'unreadable'] as const)('has no warning while the key is %s', async state => {
      const { wrapper } = await mountTab(status(state, { export_needed: true }))

      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-exported"]').exists()).toBe(false)
    })

    it('has neither the warning nor a date for a key that was imported', async () => {
      const { wrapper } = await mountTab(status('active'))

      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-exported"]').exists()).toBe(false)
    })

    it('says when the recovery file was exported, and by whom', async () => {
      const { wrapper } = await mountTab(status('active', EXPORTED))

      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(false)
      const line = wrapper.get('[data-testid="backup-key-exported"]').text()
      expect(line).toMatch(/^Recovery file exported .*2026.* by owner$/)
    })

    it('leaves out who exported it when the panel does not say', async () => {
      const { wrapper } = await mountTab(status('active', { ...EXPORTED, exported_by: null }))

      const line = wrapper.get('[data-testid="backup-key-exported"]').text()
      expect(line).toMatch(/^Recovery file exported .*2026/)
      expect(line).not.toContain(' by')
    })

    it('reads the status again once the recovery file arrived, and the warning goes', async () => {
      vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
      const { wrapper } = await mountTab(status('active', NEEDED))
      vi.mocked(api.getBackupKey).mockResolvedValue(status('active', EXPORTED))
      expect(api.getBackupKey).toHaveBeenCalledTimes(1)

      await wrapper.get('[data-testid="backup-key-export"]').trigger('click')
      await flushPromises()

      expect(api.getBackupKey).toHaveBeenCalledTimes(2)
      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="backup-key-exported"]').text()).toContain('by owner')
      // No skeleton in between, and the dialog keeps the key it shows.
      expect(wrapper.find('[data-testid="backup-key-skeleton"]').exists()).toBe(false)
      expect(byTestId('backup-key-export-fingerprint')!.textContent).toBe(FINGERPRINT)
    })

    it('keeps the warning when no recovery file arrived', async () => {
      vi.mocked(api.exportBackupKey).mockRejectedValue(refusal(429, 'Too many attempts.'))
      const { wrapper } = await mountTab(status('active', NEEDED))

      await wrapper.get('[data-testid="backup-key-export"]').trigger('click')
      await flushPromises()

      expect(api.getBackupKey).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(true)
    })

    it('keeps the status it shows when reading it again fails', async () => {
      vi.mocked(api.exportBackupKey).mockResolvedValue(RECOVERY_FILE)
      const { wrapper } = await mountTab(status('active', NEEDED))
      vi.mocked(api.getBackupKey).mockRejectedValue(refusal(502, 'The server could not be reached.'))

      await wrapper.get('[data-testid="backup-key-export"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="backup-key-error"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe(FINGERPRINT)
    })

    it('warns again after a rotation, until the new recovery file arrived', async () => {
      const rotated = status('active', { fingerprint: 'ffffeeeeddddcccc', keys_held: 2, ...NEEDED })
      vi.mocked(api.rotateBackupKey).mockResolvedValue(rotated)
      // The export that follows the rotation is still on its way.
      vi.mocked(api.exportBackupKey).mockReturnValue(new Promise(() => {}))
      const { wrapper } = await mountTab(status('active', EXPORTED))
      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(false)

      await wrapper.get('[data-testid="backup-key-rotate"]').trigger('click')
      await flushPromises()
      await acknowledge()
      await click('backup-key-confirm')

      expect(wrapper.find('[data-testid="backup-key-export-needed"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="backup-key-exported"]').exists()).toBe(false)
      expect(api.getBackupKey).toHaveBeenCalledTimes(1)
    })
  })

  describe('what the panel says does not work', () => {
    const NOTICE = 'Backups made on this server are not protected with the backup key until its Engine is updated.'

    it.each(['outdated', 'unreadable', 'out_of_sync'] as const)('shows it under the sentence of a server that is %s', async engineStatus => {
      const { wrapper } = await mountTab(status('active', { engines: [engine({ status: engineStatus, notice: NOTICE })] }))

      const server = wrapper.get('[data-testid="backup-key-server"]')
      expect(server.classes()).toContain('app-message--warning')
      expect(server.get('[data-testid="backup-key-server-notice"]').text()).toBe(NOTICE)
    })

    it('shows it while the key waits for the update of the server', async () => {
      const waiting = status('waiting')
      const { wrapper } = await mountTab({ ...waiting, engines: [{ ...waiting.engines[0]!, notice: NOTICE }] })

      const message = wrapper.get('[data-testid="backup-key-waiting"]')
      expect(message.text()).toContain('too old to use it')
      expect(message.get('[data-testid="backup-key-server-notice"]').text()).toBe(NOTICE)
    })

    it('adds nothing when the panel says nothing, or the server is in sync', async () => {
      const silent = await mountTab(status('active', { engines: [engine({ status: 'out_of_sync' })] }))
      expect(silent.wrapper.find('[data-testid="backup-key-server-notice"]').exists()).toBe(false)
      silent.wrapper.unmount()

      const { wrapper } = await mountTab(status('active', { engines: [engine({ notice: NOTICE })] }))
      expect(wrapper.find('[data-testid="backup-key-server-notice"]').exists()).toBe(false)
    })
  })

  describe('unreadable', () => {
    it('offers only Import, with the reason', async () => {
      const { wrapper } = await mountTab(status('unreadable'))

      expect(wrapper.get('[data-testid="backup-key-unreadable"]').text()).toContain('its application key changed')
      expect(wrapper.find('[data-testid="backup-key-import"]').exists()).toBe(true)
      for (const action of ['enable', 'export', 'rotate', 'sync']) {
        expect(wrapper.find(`[data-testid="backup-key-${action}"]`).exists()).toBe(false)
      }
      expect(wrapper.find('[data-testid="backup-key-fingerprint"]').exists()).toBe(false)
    })

    it('shows the status an import answers', async () => {
      vi.mocked(api.importBackupKey).mockResolvedValue({
        status: status('active'),
        imported: { fingerprint: FINGERPRINT, role: 'current', added: [FINGERPRINT], engines: [{ engine_id: 1, role: 'current' }] },
      })
      const { wrapper } = await mountTab(status('unreadable'))

      await wrapper.get('[data-testid="backup-key-import"]').trigger('click')
      await flushPromises()
      const field = document.querySelector<HTMLTextAreaElement>('[data-testid="backup-key-import-modal"] textarea')!
      field.value = RECOVERY_FILE.current.key
      field.dispatchEvent(new Event('input', { bubbles: true }))
      await flushPromises()
      await click('backup-key-import-confirm')

      expect(api.importBackupKey).toHaveBeenCalledWith(RECOVERY_FILE.current.key)
      expect(wrapper.find('[data-testid="backup-key-unreadable"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="backup-key-fingerprint"]').text()).toBe(FINGERPRINT)
    })
  })
})

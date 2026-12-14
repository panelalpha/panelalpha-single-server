import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  backupKeySummary,
  canRotate,
  exportedLine,
  exportNeeded,
  importedServerText,
  importedText,
  recoveryFileName,
  recoveryFileText,
  saveRecoveryFile,
  serverLine,
  serverNotice,
  serverOf,
  serverOutdated,
  unknownKeys,
} from './backup-key'
import { engine, FINGERPRINT, RECOVERY_FILE, status } from './backup-key.fixtures'

describe('backup-key', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('serverOf is the one server of the panel, or none', () => {
    expect(serverOf(status('active'))?.engine_id).toBe(1)
    expect(serverOf(status('off', { engines: [] }))).toBeNull()
  })

  it('serverOutdated follows engines_waiting and the server\'s own flag', () => {
    expect(serverOutdated(status('off'))).toBe(false)
    expect(serverOutdated(status('off', { engines_waiting: [1] }))).toBe(true)
    expect(serverOutdated(status('off', { engines: [engine({ supported: false })] }))).toBe(true)
    expect(serverOutdated(status('waiting'))).toBe(true)
  })

  it('serverLine says nothing while no key is in use', () => {
    expect(serverLine(status('off'))).toBeNull()
    expect(serverLine(status('waiting'))).toBeNull()
    expect(serverLine(status('unreadable'))).toBeNull()
    expect(serverLine(status('active', { engines: [] }))).toBeNull()
  })

  it.each([
    ['in_sync', 'settings.backupKey.server.in_sync', 'success'],
    ['out_of_sync', 'settings.backupKey.server.out_of_sync', 'warning'],
    ['pending', 'settings.backupKey.server.pending', 'info'],
    ['outdated', 'settings.backupKey.server.outdated', 'warning'],
    ['unreadable', 'settings.backupKey.server.unreadable', 'warning'],
    ['error', 'settings.backupKey.server.error', 'error'],
  ] as const)('serverLine of a server that is %s', (engineStatus, text, variant) => {
    expect(serverLine(status('active', { engines: [engine({ status: engineStatus })] }))).toEqual({ text, variant, detail: null })
  })

  it('serverLine carries what the server answered only for an error', () => {
    expect(serverLine(status('active', { engines: [engine({ status: 'error', error: 'The server could not be reached.' })] }))?.detail).toBe('The server could not be reached.')
    expect(serverLine(status('active', { engines: [engine({ status: 'in_sync', error: 'stale' })] }))?.detail).toBeNull()
  })

  it('serverLine reads a status it does not know as out of sync', () => {
    expect(serverLine(status('active', { engines: [engine({ status: 'later' as never })] }))?.text).toBe('settings.backupKey.server.out_of_sync')
    expect(serverLine(status('active', { engines: [engine({ status: 'constructor' as never })] }))?.variant).toBe('warning')
  })

  it('serverNotice is what the panel says does not work on a server out of step', () => {
    const notice = 'Backups of this server are not protected until it has the key.'
    for (const engineStatus of ['outdated', 'unreadable', 'out_of_sync', 'pending', 'error'] as const) {
      expect(serverNotice(status('active', { engines: [engine({ status: engineStatus, notice })] }))).toBe(notice)
    }
    const waiting = status('waiting')
    expect(serverNotice({ ...waiting, engines: [{ ...waiting.engines[0]!, notice }] })).toBe(notice)
  })

  it('serverNotice says nothing without a text, for a server in sync, or while no key is held', () => {
    expect(serverNotice(status('active', { engines: [engine({ status: 'out_of_sync' })] }))).toBeNull()
    expect(serverNotice(status('active', { engines: [engine({ status: 'out_of_sync', notice: '  ' })] }))).toBeNull()
    expect(serverNotice(status('active', { engines: [engine({ status: 'in_sync', notice: 'stale' })] }))).toBeNull()
    expect(serverNotice(status('active', { engines: [] }))).toBeNull()
    expect(serverNotice(status('off', { engines: [engine({ status: 'outdated', notice: 'x' })] }))).toBeNull()
    expect(serverNotice(status('unreadable', { engines: [engine({ status: 'outdated', notice: 'x' })] }))).toBeNull()
    // An answer of a panel that does not send the field yet.
    expect(serverNotice(status('active', { engines: [engine({ status: 'outdated', notice: undefined as never })] }))).toBeNull()
  })

  it('exportNeeded follows the panel, only where the tab offers the export', () => {
    expect(exportNeeded(status('active', { export_needed: true }))).toBe(true)
    expect(exportNeeded(status('waiting', { export_needed: true }))).toBe(true)
    expect(exportNeeded(status('active'))).toBe(false)
    expect(exportNeeded(status('off', { export_needed: true }))).toBe(false)
    expect(exportNeeded(status('unreadable', { export_needed: true }))).toBe(false)
    expect(exportNeeded(status('active', { export_needed: undefined as never }))).toBe(false)
  })

  it('exportedLine says when the recovery file was exported, and by whom when the panel names them', () => {
    const at = '2026-11-03T09:00:00Z'
    expect(exportedLine(status('active', { exported_at: at, exported_by: 'owner' }))).toEqual({ text: 'settings.backupKey.exportedBy', at, by: 'owner' })
    expect(exportedLine(status('waiting', { exported_at: at }))).toEqual({ text: 'settings.backupKey.exported', at, by: null })
    expect(exportedLine(status('active', { exported_at: at, exported_by: ' ' }))).toEqual({ text: 'settings.backupKey.exported', at, by: null })
  })

  it('exportedLine says nothing while an export is needed, none was made, or no key is held', () => {
    const at = '2026-11-03T09:00:00Z'
    // The date of an earlier key's export says nothing about the current one.
    expect(exportedLine(status('active', { export_needed: true, exported_at: at }))).toBeNull()
    expect(exportedLine(status('active'))).toBeNull()
    expect(exportedLine(status('off', { exported_at: at }))).toBeNull()
    expect(exportedLine(status('unreadable', { exported_at: at }))).toBeNull()
  })

  it('unknownKeys lists each key the server holds and the panel does not once', () => {
    expect(unknownKeys(status('active'))).toEqual([])
    expect(unknownKeys(status('active', { engines: [engine({ unknown_keys: ['aa', 'bb', 'aa'] })] }))).toEqual(['aa', 'bb'])
  })

  it('canRotate until the panel keeps as many keys as a server holds', () => {
    expect(canRotate(status('active', { keys_held: 15, max_keys: 16 }))).toBe(true)
    expect(canRotate(status('active', { keys_held: 16, max_keys: 16 }))).toBe(false)
  })

  it('importedText names what the import did with the key', () => {
    const imported = { fingerprint: FINGERPRINT, added: [], engines: [] }
    expect(importedText({ ...imported, role: 'current' })).toBe('settings.backupKey.imported.current')
    expect(importedText({ ...imported, role: 'earlier' })).toBe('settings.backupKey.imported.earlier')
    expect(importedText({ ...imported, role: 'held' })).toBe('settings.backupKey.imported.held')
  })

  it('importedServerText says whether the server held the key, and nothing for a key the panel had', () => {
    const imported = { fingerprint: FINGERPRINT, added: [FINGERPRINT] }
    expect(importedServerText({ ...imported, role: 'earlier', engines: [{ engine_id: 1, role: 'earlier' }] })).toBe('settings.backupKey.imported.serverHeld')
    expect(importedServerText({ ...imported, role: 'current', engines: [] })).toBe('settings.backupKey.imported.serverGiven')
    expect(importedServerText({ ...imported, role: 'held', engines: [{ engine_id: 1, role: 'current' }] })).toBeNull()
  })

  it('recoveryFileName is built from the fingerprint and nothing else of it', () => {
    expect(recoveryFileName(FINGERPRINT)).toBe(`panelalpha-backup-key-${FINGERPRINT}.json`)
    expect(recoveryFileName('../a b/c')).toBe('panelalpha-backup-key-abc.json')
  })

  it('recoveryFileText is the whole export answer as readable JSON', () => {
    const text = recoveryFileText(RECOVERY_FILE)
    expect(JSON.parse(text)).toEqual(RECOVERY_FILE)
    expect(text).toContain('\n  "format": "panelalpha-backup-key"')
    expect(text.endsWith('}\n')).toBe(true)
  })

  it('saveRecoveryFile saves a JSON blob under the file name and frees its URL', async () => {
    let blob: Blob | undefined
    const create = vi.fn((value: Blob) => {
      blob = value
      return 'blob:recovery'
    })
    const revoke = vi.fn()
    vi.stubGlobal('URL', { createObjectURL: create, revokeObjectURL: revoke })
    const clicked = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})

    saveRecoveryFile(RECOVERY_FILE)

    const link = clicked.mock.contexts[0] as HTMLAnchorElement
    expect(clicked).toHaveBeenCalledTimes(1)
    expect(link.getAttribute('href')).toBe('blob:recovery')
    expect(link.download).toBe(`panelalpha-backup-key-${FINGERPRINT}.json`)
    expect(blob?.type).toBe('application/json')
    expect(JSON.parse(await blob!.text())).toEqual(RECOVERY_FILE)
    expect(revoke).toHaveBeenCalledTimes(1)
    vi.unstubAllGlobals()
  })

  it('backupKeySummary says the state in a few words, and the one thing that needs the owner most', () => {
    expect(backupKeySummary(status('off'))).toEqual({ status: 'settings.backupKey.status.off', attention: null })
    expect(backupKeySummary(status('waiting'))).toEqual({ status: 'settings.backupKey.status.waiting', attention: null })
    expect(backupKeySummary(status('active'))).toEqual({ status: 'settings.backupKey.status.active', attention: null })
    expect(backupKeySummary(status('unreadable', { export_needed: true }))).toEqual({ status: 'settings.backupKey.status.unreadable', attention: 'settings.backupKey.attention.unreadable' })
    const unknown = [engine({ unknown_keys: ['ffff000011112222'], status: 'out_of_sync' })]
    expect(backupKeySummary(status('active', { export_needed: true, engines: unknown })).attention).toBe('settings.backupKey.attention.exportNeeded')
    expect(backupKeySummary(status('active', { engines: unknown })).attention).toBe('settings.backupKey.attention.unknownKeys')
    expect(backupKeySummary(status('active', { engines: [engine({ status: 'error', error: 'refused' })] })).attention).toBe('settings.backupKey.attention.server')
    // The key on its way to the server needs nothing of the owner.
    expect(backupKeySummary(status('active', { engines: [engine({ status: 'pending' })] })).attention).toBeNull()
  })
})

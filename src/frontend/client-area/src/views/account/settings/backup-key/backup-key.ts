import type { BackupKeyCopyKey } from './backup-key-copy'
import type { BackupKeyEngine, BackupKeyImported, BackupKeyRecoveryFile, BackupKeyStatus } from './backup-key.api'
import type { MessageVariant } from '@/shared/ui/message/app-message'

// What the Backup key row and its dialog show for a status, without the components.

/** The server of a single-user panel: its one Engine. */
export function serverOf (status: BackupKeyStatus): BackupKeyEngine | null {
  return status.engines[0] ?? null
}

/** The server's PanelAlpha Engine is too old for a backup key: a key can be made, and it is given to the server after the update. */
export function serverOutdated (status: BackupKeyStatus): boolean {
  return status.engines_waiting.length > 0 || serverOf(status)?.supported === false
}

export interface ServerLine {
  text: BackupKeyCopyKey
  variant: MessageVariant
  /** What the server answered the last sync with, shown after the text. */
  detail: string | null
}

const SERVER_LINES: Readonly<Record<string, Omit<ServerLine, 'detail'>>> = {
  in_sync: { text: 'settings.backupKey.server.in_sync', variant: 'success' },
  out_of_sync: { text: 'settings.backupKey.server.out_of_sync', variant: 'warning' },
  pending: { text: 'settings.backupKey.server.pending', variant: 'info' },
  waiting: { text: 'settings.backupKey.server.pending', variant: 'info' },
  outdated: { text: 'settings.backupKey.server.outdated', variant: 'warning' },
  unreadable: { text: 'settings.backupKey.server.unreadable', variant: 'warning' },
  error: { text: 'settings.backupKey.server.error', variant: 'error' },
}

/** How the server stands to the key in use; `null` when no key is in use or the panel names no server. A status this version does not know reads as out of sync. */
export function serverLine (status: BackupKeyStatus): ServerLine | null {
  const server = serverOf(status)
  if (status.state !== 'active' || !server) {
    return null
  }
  const line = Object.hasOwn(SERVER_LINES, server.status) ? SERVER_LINES[server.status]! : SERVER_LINES.out_of_sync!
  return { ...line, detail: server.status === 'error' && server.error ? server.error : null }
}

/**
 * What the panel says does not work on the server while it is out of step with the key (an Engine too old for it, one that cannot read
 * its keys, or one not given the key yet); `null` when the panel says nothing, and for a server in sync.
 */
export function serverNotice (status: BackupKeyStatus): string | null {
  const server = serverOf(status)
  if (!server || server.status === 'in_sync' || (status.state !== 'active' && status.state !== 'waiting')) {
    return null
  }
  return server.notice?.trim() || null
}

/** The current key has no recovery file yet: the tab warns until one is exported. Only where the tab offers the export. */
export function exportNeeded (status: BackupKeyStatus): boolean {
  return status.export_needed === true && (status.state === 'active' || status.state === 'waiting')
}

export interface ExportedLine {
  text: BackupKeyCopyKey
  at: string
  by: string | null
}

/** When the recovery file of the current key was exported, and by whom when the panel names them; `null` while an export is still needed or none was made. */
export function exportedLine (status: BackupKeyStatus): ExportedLine | null {
  if (exportNeeded(status) || !status.exported_at || (status.state !== 'active' && status.state !== 'waiting')) {
    return null
  }
  const by = status.exported_by?.trim() || null
  return { text: by ? 'settings.backupKey.exportedBy' : 'settings.backupKey.exported', at: status.exported_at, by }
}

/** Fingerprints of the keys the server holds and the panel does not: they have to be imported. */
export function unknownKeys (status: BackupKeyStatus): string[] {
  return [...new Set(status.engines.flatMap(engine => engine.unknown_keys))]
}

export interface BackupKeySummary {
  /** The short status on the right of the row. */
  status: BackupKeyCopyKey
  /** The one line under the description when the key needs the owner, the most urgent first; `null` when nothing does. */
  attention: BackupKeyCopyKey | null
}

const SUMMARY_STATUS: Readonly<Record<BackupKeyStatus['state'], BackupKeyCopyKey>> = {
  off: 'settings.backupKey.status.off',
  waiting: 'settings.backupKey.status.waiting',
  active: 'settings.backupKey.status.active',
  unreadable: 'settings.backupKey.status.unreadable',
}

/** The Backup key row of Settings > Backups: the state in a few words, and what needs the owner. */
export function backupKeySummary (status: BackupKeyStatus): BackupKeySummary {
  const text = Object.hasOwn(SUMMARY_STATUS, status.state) ? SUMMARY_STATUS[status.state] : 'settings.backupKey.status.unknown'
  const server = serverLine(status)
  let attention: BackupKeyCopyKey | null = null
  if (status.state === 'unreadable') {
    attention = 'settings.backupKey.attention.unreadable'
  } else if (exportNeeded(status)) {
    attention = 'settings.backupKey.attention.exportNeeded'
  } else if (unknownKeys(status).length > 0) {
    attention = 'settings.backupKey.attention.unknownKeys'
  } else if (server && (server.variant === 'warning' || server.variant === 'error')) {
    attention = 'settings.backupKey.attention.server'
  }
  return { status: text, attention }
}

/** A rotation adds a key, and the panel keeps no more than a server holds. */
export function canRotate (status: BackupKeyStatus): boolean {
  return status.keys_held < status.max_keys
}

/** The sentence for what an import did with the key. */
export function importedText (imported: BackupKeyImported): BackupKeyCopyKey {
  if (imported.role === 'current') {
    return 'settings.backupKey.imported.current'
  }
  return imported.role === 'earlier' ? 'settings.backupKey.imported.earlier' : 'settings.backupKey.imported.held'
}

/** Whether the server held the imported key before the import; `null` for a key the panel had already (nothing changed there). */
export function importedServerText (imported: BackupKeyImported): BackupKeyCopyKey | null {
  if (imported.role === 'held') {
    return null
  }
  return imported.engines.length > 0 ? 'settings.backupKey.imported.serverHeld' : 'settings.backupKey.imported.serverGiven'
}

/** `panelalpha-backup-key-<fingerprint>.json`; anything but letters and digits is dropped from the fingerprint. */
export function recoveryFileName (fingerprint: string): string {
  return `panelalpha-backup-key-${fingerprint.replaceAll(/[^0-9a-z]/gi, '')}.json`
}

/** The recovery file as it is saved: the whole export answer, readable. */
export function recoveryFileText (file: BackupKeyRecoveryFile): string {
  return `${JSON.stringify(file, null, 2)}\n`
}

/** Saves the recovery file from the browser; the text never leaves it. */
export function saveRecoveryFile (file: BackupKeyRecoveryFile): void {
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob([recoveryFileText(file)], { type: 'application/json' }))
  link.download = recoveryFileName(file.current.fingerprint)
  link.click()
  URL.revokeObjectURL(link.href)
}

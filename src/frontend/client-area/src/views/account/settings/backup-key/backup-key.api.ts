import { api } from '@/shared/api/client'

// `/community/backup-key`: the key the panel makes and gives to its server, which seals the secret values of each backup's manifest with
// it. Every answer but the export is `{ data: status }`, and no status holds a key.

/** What the panel knows of the key: none, made but not usable by the server yet, in use, or stored but no longer readable. */
export type BackupKeyState = 'off' | 'waiting' | 'active' | 'unreadable'

export type BackupKeyEngineStatus = 'outdated' | 'waiting' | 'pending' | 'in_sync' | 'out_of_sync' | 'unreadable' | 'error'

/** A key the panel still keeps for reading older backups. */
export interface BackupKeyEarlier {
  fingerprint: string
  created_at: string | null
}

/** The keys of one server as its last check found them. A single-user panel has one. */
export interface BackupKeyEngine {
  engine_id: number
  /** Whether its PanelAlpha Engine can take a backup key at all. */
  supported: boolean
  status: BackupKeyEngineStatus
  fingerprint: string | null
  set_at: string | null
  earlier: string[]
  /** Fingerprints of keys the server holds and the panel does not. */
  unknown_keys: string[]
  /** Fingerprints of keys the panel keeps and the server does not hold. */
  missing_keys: string[]
  unreadable: boolean
  error_code: string | null
  error: string | null
  checked_at: string | null
  synced_at: string | null
  /** What does not work on the server while it is out of step with the panel, as the panel words it; `null` when nothing is. */
  notice: string | null
}

export interface BackupKeyStatus {
  state: BackupKeyState
  fingerprint: string | null
  created_at: string | null
  activated_at: string | null
  /** When the recovery file of the current key was last exported, and who did it. */
  exported_at: string | null
  exported_by: string | null
  /** A current key exists and its recovery file was never exported: after Enable and after every rotation, until an export. */
  export_needed: boolean
  earlier: BackupKeyEarlier[]
  keys_held: number
  max_keys: number
  engine_feature: string
  engines: BackupKeyEngine[]
  /** The servers whose Engine is too old for a backup key. */
  engines_waiting: number[]
  warnings: string[]
}

export type BackupKeyImportRole = 'current' | 'earlier' | 'held'

/** What an import did: `held` is a key the panel had already. `engines` are the servers that held it before the import. */
export interface BackupKeyImported {
  fingerprint: string
  role: BackupKeyImportRole
  added: string[]
  engines: { engine_id: number, role: 'current' | 'earlier' }[]
}

export interface BackupKeyImportResult {
  status: BackupKeyStatus
  imported: BackupKeyImported
}

export interface BackupKeyExportedKey {
  fingerprint: string
  key: string
  created_at: string | null
}

/** The recovery file: the one answer that holds keys. It is saved as it came and kept nowhere else. */
export interface BackupKeyRecoveryFile {
  format: string
  version: number
  exported_at: string
  current: BackupKeyExportedKey
  earlier: BackupKeyExportedKey[]
}

const BASE = '/community/backup-key'

/** `GET /community/backup-key`. */
export async function getBackupKey (): Promise<BackupKeyStatus> {
  const { data } = await api.get<{ data: BackupKeyStatus }>(BASE)
  return data.data
}

/** `POST /community/backup-key`: makes the key. 409 `backup_key_already_enabled`. */
export async function enableBackupKey (): Promise<BackupKeyStatus> {
  const { data } = await api.post<{ data: BackupKeyStatus }>(BASE)
  return data.data
}

/** `POST /community/backup-key/rotate`: a new current key; the old one stays as an earlier key. 409 `backup_keys_full`. */
export async function rotateBackupKey (): Promise<BackupKeyStatus> {
  const { data } = await api.post<{ data: BackupKeyStatus }>(`${BASE}/rotate`)
  return data.data
}

/** `POST /community/backup-key/sync`: gives the server the panel's keys now. */
export async function syncBackupKey (): Promise<BackupKeyStatus> {
  const { data } = await api.post<{ data: BackupKeyStatus }>(`${BASE}/sync`)
  return data.data
}

/** `POST /community/backup-key/import`: `key` is the 44-character key or the whole text of a recovery file. 422 `backup_key_invalid`. */
export async function importBackupKey (key: string): Promise<BackupKeyImportResult> {
  const { data } = await api.post<{ data: BackupKeyStatus, imported: BackupKeyImported }>(`${BASE}/import`, { key })
  return { status: data.data, imported: data.imported }
}

/** `DELETE /community/backup-key/keys/{fingerprint}`: removes an earlier key from the panel and the server. 422 `backup_key_is_current`. */
export async function removeBackupKey (fingerprint: string): Promise<BackupKeyStatus> {
  const { data } = await api.delete<{ data: BackupKeyStatus }>(`${BASE}/keys/${encodeURIComponent(fingerprint)}`)
  return data.data
}

/**
 * `POST /community/backup-key/export`: the recovery file. A session that has not confirmed its password recently is answered 423
 * (`confirmPassword` of `@/entities/project/ui/secrets/secret.api` has to run first); the route is throttled (429). An owner with
 * two-factor authentication also sends the authenticator's current `code`: without it, or with a wrong one, the answer is 422 on `code`
 * ({@link exportCodeRefusal}).
 */
export async function exportBackupKey (code?: string): Promise<BackupKeyRecoveryFile> {
  const { data } = code === undefined
    ? await api.post<{ data: BackupKeyRecoveryFile }>(`${BASE}/export`)
    : await api.post<{ data: BackupKeyRecoveryFile }>(`${BASE}/export`, { code })
  return data.data
}

/** The message of an export refused for its two-factor `code` (422 on `code`), or `null` for any other failure. */
export function exportCodeRefusal (error: unknown): string | null {
  const response = (error as { response?: { status?: unknown, data?: { errors?: unknown } } } | null | undefined)?.response
  if (response?.status !== 422 || !response.data?.errors || typeof response.data.errors !== 'object') {
    return null
  }
  const messages = (response.data.errors as Record<string, unknown>).code
  const first = Array.isArray(messages) ? messages[0] : messages
  return typeof first === 'string' && first !== '' ? first : null
}

/**
 * What still needs one key, counted on the server when the removal dialog opens: its own backups and the ones kept from deleted
 * projects that are sealed with the key, and what it could not tell – `backups_unknown` backups written before the server recorded how
 * they are sealed (they may still need the key), and the server when it did not answer (`engines_unread`) or does not say how its
 * backups are sealed (`engines_not_counted`).
 */
export interface BackupKeyUsage {
  fingerprint: string
  backups: number
  backups_unknown: number
  templates: number
  stores: number
  stores_unread: number
  engines: number
  engines_not_counted: number[]
  engines_unread: number[]
}

/** `GET /community/backup-key/keys/{fingerprint}/usage`: asked for when the removal dialog opens, never on a page load. */
export async function getBackupKeyUsage (fingerprint: string): Promise<BackupKeyUsage> {
  const { data } = await api.get<{ data: BackupKeyUsage }>(`${BASE}/keys/${encodeURIComponent(fingerprint)}/usage`)
  return data.data
}

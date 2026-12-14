import type { BackupKeyEngine, BackupKeyRecoveryFile, BackupKeyState, BackupKeyStatus } from './backup-key.api'

// Test data of the Backup key tab. The keys are made up: 44 characters, as an exported one.

export const FINGERPRINT = 'a1b2c3d4e5f60718'
export const EARLIER_FINGERPRINT = '00aa11bb22cc33dd'

export function engine (over: Partial<BackupKeyEngine> = {}): BackupKeyEngine {
  return {
    engine_id: 1,
    supported: true,
    status: 'in_sync',
    fingerprint: FINGERPRINT,
    set_at: '2026-11-02T10:00:05Z',
    earlier: [],
    unknown_keys: [],
    missing_keys: [],
    unreadable: false,
    error_code: null,
    error: null,
    checked_at: '2026-11-03T08:00:00Z',
    synced_at: '2026-11-02T10:00:05Z',
    notice: null,
    ...over,
  }
}

/** A status of each state as the panel answers it, its key imported (no export is asked for, none was made); `over` replaces fields. */
export function status (state: BackupKeyState, over: Partial<BackupKeyStatus> = {}): BackupKeyStatus {
  const off = state === 'off'
  const held = off || state === 'unreadable' ? 0 : 1
  const outdated = engine({ supported: false, status: 'outdated', fingerprint: null, set_at: null, synced_at: null })
  return {
    state,
    fingerprint: held ? FINGERPRINT : null,
    created_at: held ? '2026-11-02T10:00:00Z' : null,
    activated_at: state === 'active' ? '2026-11-02T10:00:05Z' : null,
    exported_at: null,
    exported_by: null,
    export_needed: false,
    earlier: [],
    keys_held: held,
    max_keys: 16,
    engine_feature: 'backup_manifest_key',
    engines: [state === 'waiting' ? outdated : engine(state === 'active' ? {} : { status: 'waiting', fingerprint: null, set_at: null, synced_at: null })],
    engines_waiting: state === 'waiting' ? [1] : [],
    warnings: [],
    ...over,
  }
}

export const RECOVERY_FILE: BackupKeyRecoveryFile = {
  format: 'panelalpha-backup-key',
  version: 1,
  exported_at: '2026-11-03T09:00:00Z',
  current: { fingerprint: FINGERPRINT, key: 'Q3VycmVudEtleUN1cnJlbnRLZXlDdXJyZW50S2V5MDE=', created_at: '2026-11-02T10:00:00Z' },
  earlier: [{ fingerprint: EARLIER_FINGERPRINT, key: 'RWFybGllcktleUVhcmxpZXJLZXlFYXJsaWVyS2V5MDE=', created_at: '2026-10-01T10:00:00Z' }],
}

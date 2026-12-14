import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import {
  enableBackupKey,
  exportBackupKey,
  exportCodeRefusal,
  getBackupKey,
  getBackupKeyUsage,
  importBackupKey,
  removeBackupKey,
  rotateBackupKey,
  syncBackupKey,
} from './backup-key.api'
import { RECOVERY_FILE, status } from './backup-key.fixtures'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

describe('backup-key.api', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('getBackupKey reads GET /community/backup-key and unwraps data', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: status('off') } })

    await expect(getBackupKey()).resolves.toEqual(status('off'))
    expect(api.get).toHaveBeenCalledWith('/community/backup-key')
  })

  it('getBackupKey answers the export of the recovery file and what the server cannot do, as the panel sent them', async () => {
    const sent = {
      ...status('active'),
      exported_at: null,
      exported_by: null,
      export_needed: true,
      warnings: ['export_needed', 'engines_out_of_sync'],
      engines: [{ ...status('active').engines[0]!, status: 'out_of_sync' as const, notice: 'Backups of this server are not protected until it has the key.' }],
    }
    vi.mocked(api.get).mockResolvedValue({ data: { data: sent } })

    const answer = await getBackupKey()
    expect(answer.export_needed).toBe(true)
    expect(answer.exported_at).toBeNull()
    expect(answer.exported_by).toBeNull()
    expect(answer.warnings[0]).toBe('export_needed')
    expect(answer.engines[0]!.notice).toBe('Backups of this server are not protected until it has the key.')
  })

  it('a status of the fixtures has every field of the answer', () => {
    expect(status('active')).toMatchObject({ exported_at: null, exported_by: null, export_needed: false })
    expect(status('active').engines[0]).toMatchObject({ notice: null })
  })

  it('enableBackupKey posts no body to /community/backup-key', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: status('active') } })

    await expect(enableBackupKey()).resolves.toEqual(status('active'))
    expect(api.post).toHaveBeenCalledWith('/community/backup-key')
  })

  it('rotateBackupKey and syncBackupKey post to their routes', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: status('active') } })

    await expect(rotateBackupKey()).resolves.toEqual(status('active'))
    expect(api.post).toHaveBeenLastCalledWith('/community/backup-key/rotate')
    await expect(syncBackupKey()).resolves.toEqual(status('active'))
    expect(api.post).toHaveBeenLastCalledWith('/community/backup-key/sync')
  })

  it('importBackupKey sends { key } and answers the status with what the import did', async () => {
    const imported = { fingerprint: '00aa11bb22cc33dd', role: 'earlier' as const, added: ['00aa11bb22cc33dd'], engines: [] }
    vi.mocked(api.post).mockResolvedValue({ data: { data: status('active'), imported } })

    await expect(importBackupKey('pasted')).resolves.toEqual({ status: status('active'), imported })
    expect(api.post).toHaveBeenCalledWith('/community/backup-key/import', { key: 'pasted' })
  })

  it('removeBackupKey deletes the key by its fingerprint', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: { data: status('active') } })

    await expect(removeBackupKey('00aa11bb22cc33dd')).resolves.toEqual(status('active'))
    expect(api.delete).toHaveBeenCalledWith('/community/backup-key/keys/00aa11bb22cc33dd')
  })

  it('removeBackupKey encodes a fingerprint that is not one', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: { data: status('active') } })

    await removeBackupKey('../x')
    expect(api.delete).toHaveBeenCalledWith('/community/backup-key/keys/..%2Fx')
  })

  it('exportBackupKey posts no body and answers the recovery file', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: RECOVERY_FILE } })

    await expect(exportBackupKey()).resolves.toEqual(RECOVERY_FILE)
    expect(api.post).toHaveBeenCalledWith('/community/backup-key/export')
  })

  it('exportBackupKey sends the authenticator code of an owner with two-factor authentication', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: RECOVERY_FILE } })

    await expect(exportBackupKey('123456')).resolves.toEqual(RECOVERY_FILE)
    expect(api.post).toHaveBeenCalledWith('/community/backup-key/export', { code: '123456' })
  })

  it('exportCodeRefusal reads a 422 on the code, and nothing else', () => {
    const refused = (status: number, errors?: unknown) => ({ response: { status, data: { message: 'x', errors } } })
    expect(exportCodeRefusal(refused(422, { code: ['The entered code is invalid.'] }))).toBe('The entered code is invalid.')
    expect(exportCodeRefusal(refused(422, { key: ['Wrong.'] }))).toBeNull()
    expect(exportCodeRefusal(refused(423))).toBeNull()
    expect(exportCodeRefusal(refused(429, { code: ['Too many.'] }))).toBeNull()
    expect(exportCodeRefusal(new Error('network'))).toBeNull()
  })

  it('getBackupKeyUsage reads the count of a key by its fingerprint', async () => {
    const usage = { fingerprint: '00aa11bb22cc33dd', backups: 2, backups_unknown: 1, templates: 0, stores: 0, stores_unread: 0, engines: 1, engines_not_counted: [], engines_unread: [] }
    vi.mocked(api.get).mockResolvedValue({ data: { data: usage } })

    await expect(getBackupKeyUsage('../x')).resolves.toEqual(usage)
    expect(api.get).toHaveBeenCalledWith('/community/backup-key/keys/..%2Fx/usage')
  })
})

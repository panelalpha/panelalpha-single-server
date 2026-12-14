import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { appCredentialsPointer, dismissAppCredentials, offeredAppCredentials, revealAppCredentials } from './app-credentials.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), post: vi.fn() },
}))

const pointer = {
  available: true,
  login_url: 'https://notes.example.com/.dashboard/login',
  fields: [{ kind: 'username' }, { kind: 'password' }],
  revealable: true,
}

describe('appCredentialsPointer', () => {
  it('keeps a pointer this user may read, also after "Do not show again"', () => {
    expect(appCredentialsPointer(pointer)).toEqual(pointer)
    expect(appCredentialsPointer({ ...pointer, dismissed: true })).toEqual(pointer)
  })

  it.each([
    ['an older panel without the key', undefined],
    ['no login', { ...pointer, available: false, fields: [] }],
    ['a share without the privilege', { ...pointer, revealable: false }],
    ['no field of a known kind', { ...pointer, fields: [{ kind: 'token' }] }],
    ['not an object', 'yes'],
  ])('drops %s', (_case, raw) => {
    expect(appCredentialsPointer(raw)).toBeNull()
    expect(offeredAppCredentials(raw)).toBeNull()
  })

  it('drops a login page that is no web address', () => {
    expect(appCredentialsPointer({ ...pointer, login_url: 'javascript:alert(1)' })?.login_url).toBeNull()
  })
})

describe('offeredAppCredentials', () => {
  it('keeps a pointer this user may read', () => {
    expect(offeredAppCredentials(pointer)).toEqual(pointer)
  })

  it.each([
    ['an older panel without the key', undefined],
    ['no login', { ...pointer, available: false, fields: [] }],
    ['a share without the privilege', { ...pointer, revealable: false }],
    ['a user who ticked "Do not show again"', { ...pointer, dismissed: true }],
    ['no field of a known kind', { ...pointer, fields: [{ kind: 'token' }] }],
    ['not an object', 'yes'],
  ])('offers nothing for %s', (_case, raw) => {
    expect(offeredAppCredentials(raw)).toBeNull()
  })

  it('offers it while this user has not dismissed it', () => {
    expect(offeredAppCredentials({ ...pointer, dismissed: false })).toEqual(pointer)
  })

  it('drops a login page that is no web address', () => {
    expect(offeredAppCredentials({ ...pointer, login_url: 'javascript:alert(1)' })?.login_url).toBeNull()
  })
})

describe('revealAppCredentials', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('reads the values of the project now', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: {
      available: true,
      login_url: 'https://notes.example.com/.dashboard/login',
      created_at: '2026-12-01T10:00:00+00:00',
      fields: [
        { kind: 'username', name: 'PA_SB_ADMIN_USER', value: 'admin' },
        { kind: 'password', name: 'PA_SB_ADMIN_PASSWORD', value: 's3cret' },
      ],
      note: null,
    } } })

    expect(await revealAppCredentials(7)).toEqual({
      available: true,
      login_url: 'https://notes.example.com/.dashboard/login',
      created_at: '2026-12-01T10:00:00+00:00',
      fields: [
        { kind: 'username', name: 'PA_SB_ADMIN_USER', value: 'admin' },
        { kind: 'password', name: 'PA_SB_ADMIN_PASSWORD', value: 's3cret' },
      ],
      note: null,
    })
    expect(api.get).toHaveBeenCalledWith('/instances/7/app-credentials')
  })

  it('keeps the note of a left-out password', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: {
      available: true,
      login_url: null,
      created_at: null,
      fields: [{ kind: 'username', name: 'U', value: 'admin' }],
      note: 'Use the password you set on the first visit.',
    } } })

    const credentials = await revealAppCredentials(7)
    expect(credentials.fields).toHaveLength(1)
    expect(credentials.note).toBe('Use the password you set on the first visit.')
  })

  it('rejects when the request fails', async () => {
    const failure = new Error('network')
    vi.mocked(api.get).mockRejectedValueOnce(failure)

    await expect(revealAppCredentials(7)).rejects.toBe(failure)
  })
})

describe('dismissAppCredentials', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('records the dismissal of the project', async () => {
    vi.mocked(api.post).mockResolvedValueOnce({ data: { data: { dismissed: true } } })

    await dismissAppCredentials(7)
    expect(api.post).toHaveBeenCalledWith('/instances/7/app-credentials/dismiss')
  })
})

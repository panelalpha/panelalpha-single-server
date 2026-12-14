import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { renewSessionSignal, runSessionClearedHandlers } from '@/shared/session/session-reset'
import { getDetectedCertificate } from './instance-ssl.api'

vi.mock('@/shared/api/client', () => ({ api: { get: vi.fn() } }))

const cert = { self_signed: false, name_match: true, issuer_name: 'Lets Encrypt' }

describe('instance-ssl.api', () => {
  beforeEach(() => {
    renewSessionSignal()
    vi.mocked(api.get).mockReset()
  })

  it('asks the detected certificate of the domain with the session signal', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await expect(getDetectedCertificate(5, 'wp.test')).resolves.toEqual(cert)

    expect(api.get).toHaveBeenCalledWith(
      '/server-accounts/5/ssl/certificate/detected?domain=wp.test',
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    )
  })

  it('sends nothing after a sign-out or a 401 and answers null (the project list padlocks after logout)', async () => {
    runSessionClearedHandlers()

    await expect(getDetectedCertificate(5, 'wp.test')).resolves.toBeNull()
    expect(api.get).not.toHaveBeenCalled()
  })
})

import { CanceledError } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { renewSessionSignal, runSessionClearedHandlers } from '@/shared/session/session-reset'
import {
  getCertificateEligibility,
  getDetectedCertificate,
  getDetectedCertificateByUrl,
  getInstalledCertificate,
  getSslCheck,
  installCertificate,
  listSslOffers,
  orderCertificate,
  removeCertificate,
  resetCertificateCache,
  resetSslCaches,
  retryCertificate,
} from './ssl-certificates.api'

vi.mock('@/shared/api/client', () => ({ api: { delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const cert = { self_signed: false, name_match: true, issuer_name: 'Lets Encrypt' }
// Every certificate read carries the session signal, so a sign-out stops it.
const withSignal = expect.objectContaining({ signal: expect.any(AbortSignal) })

describe('ssl-certificates.api', () => {
  beforeEach(() => {
    renewSessionSignal()
    resetSslCaches()
    vi.mocked(api.get).mockReset()
    vi.mocked(api.delete).mockReset()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('asks the installed and the detected endpoint of the account for the domain', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await expect(getInstalledCertificate(11, 'a.test')).resolves.toEqual(cert)
    await expect(getDetectedCertificate(11, 'a.test')).resolves.toEqual(cert)

    expect(api.get).toHaveBeenNthCalledWith(1, '/server-accounts/11/ssl/certificate/installed?domain=a.test', withSignal)
    expect(api.get).toHaveBeenNthCalledWith(2, '/server-accounts/11/ssl/certificate/detected?domain=a.test', withSignal)
  })

  it('caches a certificate per account and domain', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await getInstalledCertificate(11, 'a.test')
    await getInstalledCertificate(11, 'a.test')
    expect(api.get).toHaveBeenCalledTimes(1)

    await getInstalledCertificate(12, 'a.test')
    await getInstalledCertificate(11, 'b.test')
    expect(api.get).toHaveBeenCalledTimes(3)
  })

  it('forgets the cached certificates when the session is cleared (sign-out, 401)', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await getInstalledCertificate(11, 'a.test')
    runSessionClearedHandlers()
    // the next sign-in
    renewSessionSignal()
    await getInstalledCertificate(11, 'a.test')

    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('asks nothing once the session ended (sign-out, 401) and answers null, until the next sign-in', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })
    runSessionClearedHandlers()

    await expect(getDetectedCertificate(11, 'a.test')).resolves.toBeNull()
    await expect(getInstalledCertificate(11, 'a.test')).resolves.toBeNull()
    await expect(getDetectedCertificateByUrl(7)).resolves.toBeNull()
    expect(api.get).not.toHaveBeenCalled()

    renewSessionSignal()
    await expect(getDetectedCertificate(11, 'a.test')).resolves.toEqual(cert)
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('aborts a read in flight when the session ends and answers null, not the 401 error', async () => {
    vi.mocked(api.get).mockImplementation((_url, config) => new Promise((_resolve, reject) => {
      config?.signal?.addEventListener?.('abort', () => reject(new CanceledError()))
    }))

    const pending = getDetectedCertificate(11, 'a.test')
    runSessionClearedHandlers()

    await expect(pending).resolves.toBeNull()
  })

  it('still rejects a failed read while signed in', async () => {
    vi.mocked(api.get).mockRejectedValue(new CanceledError())

    await expect(getDetectedCertificate(11, 'a.test')).rejects.toBeInstanceOf(CanceledError)
  })

  it('does not cache a null answer', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: null } })

    await expect(getInstalledCertificate(11, 'a.test')).resolves.toBeNull()
    await getInstalledCertificate(11, 'a.test')

    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('keeps the installed and the detected certificates apart', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await getInstalledCertificate(11, 'a.test')
    await getDetectedCertificate(11, 'a.test')

    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('skipCache asks the detected endpoint again', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await getDetectedCertificate(11, 'a.test')
    await getDetectedCertificate(11, 'a.test', true)

    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('resetCertificateCache forgets the certificates of that account only', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })
    await getInstalledCertificate(11, 'a.test')
    await getInstalledCertificate(12, 'a.test')

    resetCertificateCache(11)
    await getInstalledCertificate(11, 'a.test')
    await getInstalledCertificate(12, 'a.test')

    expect(api.get).toHaveBeenCalledTimes(3)
  })

  it('removes the certificate of the account and domain and answers the one the domain carries now', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: { data: cert } })

    await expect(removeCertificate(11, 'a.test')).resolves.toEqual(cert)
    expect(api.delete).toHaveBeenCalledWith('/server-accounts/11/ssl/certificates/installed?domain=a.test')
  })

  it('answers null when the Engine gives the domain no certificate back', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: { data: null } })

    await expect(removeCertificate(11, 'a.test')).resolves.toBeNull()
  })

  it('rejects when the request fails, so the caller can leave the spinner on', async () => {
    vi.mocked(api.get).mockRejectedValue(new Error('boom'))

    await expect(getInstalledCertificate(11, 'a.test')).rejects.toThrow('boom')
  })

  it('caches the ssl offers for 36000 seconds', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-07T10:00:00Z'))
    vi.mocked(api.get).mockResolvedValue({ data: { data: [{ id: 1, slug: 'lets' }] } })

    await expect(listSslOffers()).resolves.toEqual([{ id: 1, slug: 'lets' }])
    vi.setSystemTime(new Date('2026-10-07T19:59:59Z'))
    await listSslOffers()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith('/ssl-offer')

    vi.setSystemTime(new Date('2026-10-07T20:00:01Z'))
    await listSslOffers()
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('asks the offers again after a failed request', async () => {
    vi.mocked(api.get).mockRejectedValueOnce(new Error('boom'))
    await expect(listSslOffers()).rejects.toThrow('boom')

    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [{ id: 1, slug: 'lets' }] } })
    await expect(listSslOffers()).resolves.toEqual([{ id: 1, slug: 'lets' }])
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('encodes the domain in the query', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await getInstalledCertificate(11, 'a.test&x=1')

    expect(api.get).toHaveBeenCalledWith('/server-accounts/11/ssl/certificate/installed?domain=a.test%26x%3D1', withSignal)
  })

  it('orders, installs and retries a certificate on the account endpoints', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: {} })
    vi.mocked(api.put).mockResolvedValue({ data: {} })

    await orderCertificate(11, 'a.test', 3)
    await installCertificate(11, { domain: 'a.test', certificate: 'CRT', key: 'KEY', cabundle: '' })
    await retryCertificate(11, 'a.test')

    expect(api.post).toHaveBeenNthCalledWith(1, '/server-accounts/11/ssl/certificates/order', { domain: 'a.test', provider_id: 3 })
    expect(api.put).toHaveBeenCalledWith('/server-accounts/11/ssl/certificates/install', {
      domain: 'a.test',
      certificate: 'CRT',
      key: 'KEY',
      cabundle: '',
      certificate_id: null,
    })
    expect(api.post).toHaveBeenNthCalledWith(2, '/server-accounts/11/ssl/certificates/retry', { domain: 'a.test' })
  })

  it('asks the detected-by-url endpoint of the instance, without a cache', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: cert } })

    await expect(getDetectedCertificateByUrl(7)).resolves.toEqual(cert)
    await getDetectedCertificateByUrl(7)

    expect(api.get).toHaveBeenCalledTimes(2)
    expect(api.get).toHaveBeenCalledWith('/instances/7/ssl/certificate/detected-by-url', withSignal)
  })

  it('answers null when the endpoint sends no certificate', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: null } })

    await expect(getDetectedCertificateByUrl(7)).resolves.toBeNull()
  })
})

describe('getCertificateEligibility', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
  })

  it('asks the eligibility of the domain and keeps the Engine\'s answer', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { issuable: false, reason: 'Shared zone.' } } })

    await expect(getCertificateEligibility(11, 'a b.test')).resolves.toEqual({ issuable: false, reason: 'Shared zone.' })
    expect(api.get).toHaveBeenCalledWith('/server-accounts/11/ssl/certificates/eligibility?domain=a%20b.test')
  })

  it('reads a failed request, an odd answer or an empty reason as unknown', async () => {
    vi.mocked(api.get).mockRejectedValueOnce(new Error('404'))
    await expect(getCertificateEligibility(11, 'a.test')).resolves.toEqual({ issuable: null, reason: null })

    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: { issuable: 'no', reason: '  ' } } })
    await expect(getCertificateEligibility(11, 'a.test')).resolves.toEqual({ issuable: null, reason: null })

    vi.mocked(api.get).mockResolvedValueOnce({ data: {} })
    await expect(getCertificateEligibility(11, 'a.test')).resolves.toEqual({ issuable: null, reason: null })
  })

  it('reads the ssl-check of the domain from the project tool route, with or without the data wrapper', async () => {
    const result = { status: 'trusted', public: { certificate: { status: 'trusted' } }, engine: null }
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: result } })
    await expect(getSslCheck(9, 'a.test')).resolves.toEqual(result)
    expect(api.get).toHaveBeenCalledWith('/instances/9/domains/a.test/ssl-check')

    vi.mocked(api.get).mockResolvedValueOnce({ data: result })
    await expect(getSslCheck(9, 'a.test')).resolves.toEqual(result)
  })
})

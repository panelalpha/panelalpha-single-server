import type { SslCheckResult, SslCheckStatus } from '@/entities/ssl/ssl-certificates.api'
import { describe, expect, it } from 'vitest'
import { SSL_CHECK_STATUS_COLOR, sslCheckBlocks } from './ssl-check'

function certificateResult (status: SslCheckStatus): SslCheckResult {
  return {
    status,
    public: { certificate: { status, issuer: 'R3', names: ['a.test', 'www.a.test'], expires_at: '2027-01-01T00:00:00Z' } },
    engine: { certificate: { status }, serves_installed: true },
  }
}

describe('sslCheckBlocks', () => {
  it.each([
    ['trusted', 'success'],
    ['self_signed', 'error'],
    ['untrusted_issuer', 'error'],
    ['expired', 'error'],
    ['not_yet_valid', 'error'],
    ['domain_mismatch', 'error'],
    ['unreadable', 'warning'],
    ['not_resolving', 'warning'],
    ['refused_address', 'warning'],
    ['unreachable', 'warning'],
  ] as const)('maps %s to the %s label', (status, color) => {
    expect(SSL_CHECK_STATUS_COLOR[status]).toBe(color)
    const blocks = sslCheckBlocks(certificateResult(status))
    expect(blocks.map(block => [block.side, block.status, block.color])).toEqual([
      ['public', status, color],
      ['engine', status, color],
    ])
  })

  it('has a colour for exactly the ten verdicts', () => {
    expect(Object.keys(SSL_CHECK_STATUS_COLOR)).toHaveLength(10)
  })

  it('carries issuer, names and expiry of a block that read a certificate', () => {
    const [publicBlock] = sslCheckBlocks(certificateResult('trusted'))

    expect(publicBlock).toMatchObject({ issuer: 'R3', names: ['a.test', 'www.a.test'], expiresAt: '2027-01-01T00:00:00Z', error: null })
  })

  it('takes the public verdict and the probe error when no certificate was read', () => {
    const blocks = sslCheckBlocks({
      status: 'not_resolving',
      public: { certificate: null, error: 'The domain does not resolve.' },
      engine: { certificate: null, refused: false, error: 'Connection refused' },
    })

    expect(blocks[0]).toMatchObject({ side: 'public', status: 'not_resolving', color: 'warning', error: 'The domain does not resolve.', issuer: null, names: [] })
    expect(blocks[1]).toMatchObject({ side: 'engine', status: 'unreachable', color: 'warning', error: 'Connection refused' })
  })

  it('says refused_address for an engine probe the Engine refused to contact', () => {
    const [block] = sslCheckBlocks({ status: 'trusted', public: null, engine: { certificate: null, refused: true, error: 'No.' } })

    expect(block).toMatchObject({ side: 'engine', status: 'refused_address' })
  })

  it('skips a side the Engine did not check', () => {
    expect(sslCheckBlocks({ status: 'trusted', public: null, engine: null })).toEqual([])
  })

  it('flags an engine certificate that is not the installed one', () => {
    const result = certificateResult('trusted')
    result.engine!.serves_installed = false

    expect(sslCheckBlocks(result).map(block => block.notInstalled)).toEqual([false, true])
  })
})

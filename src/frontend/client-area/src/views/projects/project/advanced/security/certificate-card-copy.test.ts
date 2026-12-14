import type { SslInfo } from '@/entities/ssl/ui/ssl-status'
import { describe, expect, it } from 'vitest'
import { certificateCardCopy, certificateCardState } from './certificate-card-copy'

// Advanced > Security must not say "SSL Certificate Applied" whatever the certificate is: a self-signed certificate on a
// made-up domain would contradict the overview ("SSL: Disabled") and Domains ("No SSL"). The card reads from the same payload
// as the two other places.

const CERTIFICATE: SslInfo['certificate'] = { name_match: true, self_signed: false, issuer_name: 'R3', status: 'trusted' }

describe('certificateCardState', () => {
  it('is none without an installed certificate', () => {
    expect(certificateCardState({ certificate_installed: false })).toBe('none')
    expect(certificateCardState(null)).toBe('none')
    expect(certificateCardState(undefined)).toBe('none')
  })

  it('is selfSigned for a self-signed certificate, whatever the Engine status says', () => {
    expect(certificateCardState({ certificate_installed: true, certificate: { ...CERTIFICATE, self_signed: true } })).toBe('selfSigned')
    // A self-signed certificate the Engine calls trusted is still a self-signed one for the reader.
    expect(certificateCardState({ certificate_installed: true, certificate: { ...CERTIFICATE, self_signed: true, status: 'trusted' } })).toBe('selfSigned')
  })

  it('is notTrusted for an installed certificate the Engine does not trust', () => {
    expect(certificateCardState({ certificate_installed: true, certificate: { ...CERTIFICATE, status: 'expired' } })).toBe('notTrusted')
    expect(certificateCardState({ certificate_installed: true, certificate: null })).toBe('notTrusted')
  })

  it('is trusted for a valid certificate', () => {
    expect(certificateCardState({ certificate_installed: true, certificate: CERTIFICATE })).toBe('trusted')
  })
})

describe('certificateCardCopy', () => {
  it('keeps the panel copy for a trusted certificate', () => {
    expect(certificateCardCopy({ certificate_installed: true, certificate: CERTIFICATE })).toEqual({
      title: { key: 'heading.instance.advanced.security.certificate.title' },
      subtitle: { key: 'heading.instance.advanced.security.certificate.subtitle' },
    })
  })

  it('names a self-signed certificate as such instead of "Applied"', () => {
    const copy = certificateCardCopy({ certificate_installed: true, certificate: { ...CERTIFICATE, self_signed: true } })

    expect(copy.title.defaultValue).toBe('Self-Signed Certificate')
    expect(copy.subtitle.defaultValue).toContain('self-signed')
  })

  it('says there is no certificate when there is none', () => {
    const copy = certificateCardCopy({ certificate_installed: false })

    expect(copy.title.defaultValue).toBe('No SSL Certificate')
    expect(copy.subtitle.defaultValue).toContain('No certificate')
  })

  it('gives every state a translation key of its own', () => {
    const keys = [
      certificateCardCopy({ certificate_installed: true, certificate: CERTIFICATE }).title.key,
      certificateCardCopy({ certificate_installed: true, certificate: { ...CERTIFICATE, self_signed: true } }).title.key,
      certificateCardCopy({ certificate_installed: true, certificate: { ...CERTIFICATE, status: 'expired' } }).title.key,
      certificateCardCopy({ certificate_installed: false }).title.key,
    ]

    expect(new Set(keys).size).toBe(4)
  })
})

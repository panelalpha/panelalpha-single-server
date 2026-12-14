import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
import type { SslCheckProbe, SslCheckResult, SslCheckStatus } from '@/entities/ssl/ssl-certificates.api'

// Pure mapping of an `ssl-check` answer to what the dialog shows: one block per side, each with a label colour and the certificate facts.

export type SslCheckSide = 'public' | 'engine'

/** Trusted is success; a certificate that browsers refuse is an error; a check that could not finish is a warning. */
export const SSL_CHECK_STATUS_COLOR: Record<SslCheckStatus, StatusLabelStatus> = {
  trusted: 'success',
  self_signed: 'error',
  untrusted_issuer: 'error',
  expired: 'error',
  not_yet_valid: 'error',
  domain_mismatch: 'error',
  unreadable: 'warning',
  not_resolving: 'warning',
  refused_address: 'warning',
  unreachable: 'warning',
}

export interface SslCheckBlock {
  side: SslCheckSide
  status: SslCheckStatus
  color: StatusLabelStatus
  issuer: string | null
  names: string[]
  expiresAt: string | null
  /** The probe's own words when it read no certificate. */
  error: string | null
  /** `engine` only: the webserver serves a certificate other than the installed one. */
  notInstalled: boolean
}

/** The status of one side: the certificate's own, else why there is none (the public verdict, or a refused or failed engine probe). */
function blockStatus (side: SslCheckSide, probe: SslCheckProbe, result: SslCheckResult): SslCheckStatus {
  if (probe.certificate) {
    return probe.certificate.status
  }
  if (side === 'public') {
    return result.status
  }
  return probe.refused ? 'refused_address' : 'unreachable'
}

/** The blocks to show: a side the Engine did not check (`null`) has none. */
export function sslCheckBlocks (result: SslCheckResult): SslCheckBlock[] {
  const sides: SslCheckSide[] = ['public', 'engine']
  return sides.flatMap(side => {
    const probe = result[side]
    if (!probe) {
      return []
    }
    const status = blockStatus(side, probe, result)
    return [{
      side,
      status,
      color: SSL_CHECK_STATUS_COLOR[status] ?? 'warning',
      issuer: probe.certificate?.issuer ?? null,
      names: probe.certificate?.names ?? [],
      expiresAt: probe.certificate?.expires_at ?? null,
      error: probe.certificate ? null : probe.error ?? null,
      notInstalled: side === 'engine' && probe.serves_installed === false,
    }]
  })
}

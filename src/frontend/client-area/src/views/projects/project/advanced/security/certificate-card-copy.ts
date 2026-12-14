import type { SslInfo } from '@/entities/ssl/ui/ssl-status'
import { isValidDetectedSslCert } from '@/entities/ssl/ssl-order-status'

// The title and the subtitle of the SSL certificate card of Advanced > Security. Each state says what is there: a single
// "SSL Certificate Applied" for every state would show a self-signed certificate on a made-up domain as applied while the
// overview says Disabled and Domains says No SSL.

/** A line of the card: a translation key, with the English text until the backend translations carry the key. */
export interface CertificateCardCopyLine {
  key: string
  defaultValue?: string
}

export interface CertificateCardCopy {
  title: CertificateCardCopyLine
  subtitle: CertificateCardCopyLine
}

export type CertificateCardState = 'trusted' | 'selfSigned' | 'notTrusted' | 'none'

const TITLE = 'heading.instance.advanced.security.certificate.title'
const SUBTITLE = 'heading.instance.advanced.security.certificate.subtitle'

/** The trusted certificate keeps the copy of the panel (the same two keys the old card used). */
const TRUSTED: CertificateCardCopy = {
  title: { key: TITLE },
  subtitle: { key: SUBTITLE },
}

/** Not in the backend translations yet, so the text comes from `defaultValue` until it is added there. */
const SELF_SIGNED: CertificateCardCopy = {
  title: { key: `${TITLE}.selfSigned`, defaultValue: 'Self-Signed Certificate' },
  subtitle: {
    key: `${SUBTITLE}.selfSigned`,
    defaultValue: 'The certificate this domain uses is self-signed, so browsers warn your visitors.',
  },
}

const NOT_TRUSTED: CertificateCardCopy = {
  title: { key: `${TITLE}.notTrusted`, defaultValue: 'SSL Certificate Not Trusted' },
  subtitle: {
    key: `${SUBTITLE}.notTrusted`,
    defaultValue: 'A certificate is installed for this domain, but browsers do not trust it.',
  },
}

const NONE: CertificateCardCopy = {
  title: { key: `${TITLE}.none`, defaultValue: 'No SSL Certificate' },
  subtitle: { key: `${SUBTITLE}.none`, defaultValue: 'No certificate is set up for this domain. Use Manage to order one.' },
}

/**
 * What the certificate is, from the same payload the overview card and the Domains table read: a self-signed certificate is
 * not a trusted one, and a domain without a certificate is not "applied".
 */
export function certificateCardState (ssl: SslInfo | null | undefined): CertificateCardState {
  if (!ssl?.certificate_installed) {
    return 'none'
  }
  const certificate = ssl.certificate
  if (certificate?.self_signed) {
    return 'selfSigned'
  }
  return isValidDetectedSslCert(certificate) ? 'trusted' : 'notTrusted'
}

/** The title and the subtitle of the card for that state. */
export function certificateCardCopy (ssl: SslInfo | null | undefined): CertificateCardCopy {
  switch (certificateCardState(ssl)) {
    case 'selfSigned': {
      return SELF_SIGNED
    }
    case 'notTrusted': {
      return NOT_TRUSTED
    }
    case 'none': {
      return NONE
    }
    default: {
      return TRUSTED
    }
  }
}

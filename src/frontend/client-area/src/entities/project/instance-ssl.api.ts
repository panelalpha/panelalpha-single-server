import type { DomainSslDetails } from './instance-resource'
import { api } from '@/shared/api/client'
import { whileSignedIn } from '@/shared/api/while-signed-in'

/** The certificate the server answers for the domain, or `null` (also once the session ended: no request then). */
export async function getDetectedCertificate (
  serverAccountId: number,
  domain: string,
): Promise<DomainSslDetails['detected_ssl_cert']> {
  return whileSignedIn(async signal => {
    const { data } = await api.get<{ data: DomainSslDetails['detected_ssl_cert'] }>(
      `/server-accounts/${serverAccountId}/ssl/certificate/detected?domain=${domain}`,
      { signal },
    )
    return data.data
  }, null)
}

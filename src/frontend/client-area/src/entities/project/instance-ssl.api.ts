import type { DomainSslDetails } from './instance-resource'
import { api } from '@/shared/api/client'
import { createRequestQueue } from '@/shared/api/request-queue'
import { whileSignedIn } from '@/shared/api/while-signed-in'

/** The certificate checks the project rows start on their own: each one makes the server connect to the domain, so a long list takes turns. */
export const certificateChecks = createRequestQueue(4)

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

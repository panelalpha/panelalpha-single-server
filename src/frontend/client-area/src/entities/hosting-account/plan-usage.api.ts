import type { ProjectResources } from '@/entities/project/instance-resource'
import { cachedGet } from '@/shared/api/cached-get'

export interface ServerAccountUsage {
  data: Record<string, { usage: number, maximum: number | null } | undefined>
  supported_metrics: Record<string, boolean | undefined>
  /** The project's `resources` block (its container limits and latest sample); null or absent when the server has none. */
  resources?: ProjectResources | null
}

/** `GET /server-accounts/{id}/usage`: a new request on every later second. */
export async function getServerAccountUsage (accountId: number): Promise<ServerAccountUsage> {
  const { data } = await cachedGet<ServerAccountUsage>(`/server-accounts/${accountId}/usage`, 0)
  return data
}

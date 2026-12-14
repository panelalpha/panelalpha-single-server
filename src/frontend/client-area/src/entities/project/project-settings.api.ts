import { api } from '@/shared/api/client'

// The project settings of the Engine (`/instances/{id}/settings[/{key}]`). The client rewrites `instances` to `projects`. Reads are open to
// anyone with access to the project; writes are for the owner only. A secret comes back redacted: `set` says whether a value is stored.

/** The key of the Cloudflare API token. */
export const CLOUDFLARE_TOKEN_KEY = 'cloudflare-api-token'

export interface ProjectSetting {
  key: string
  value: string | null
  set: boolean
  secret: boolean
}

/** `GET /instances/{id}/settings`: every setting the Engine knows. The Engine answers `{ data: [...] }`; a bare list is read too. */
export async function listProjectSettings (instanceId: number | string): Promise<ProjectSetting[]> {
  const { data } = await api.get<{ data?: ProjectSetting[] } | ProjectSetting[]>(`/instances/${instanceId}/settings`)
  const list = Array.isArray(data) ? data : data.data
  return Array.isArray(list) ? list : []
}

/** Whether a value is stored for the key. A key the list does not have (an older Engine) counts as not set. */
export function isProjectSettingSet (settings: ProjectSetting[], key: string): boolean {
  return settings.some(setting => setting.key === key && setting.set)
}

/** What a set answers: `taskId` is the redeploy a changed `workload` queued, `null` for every other setting. */
export interface ProjectSettingResult {
  taskId: number | null
}

/** `PUT /instances/{id}/settings/{key}` with `{ value }`. A refused value is a 422 on `value`. */
export async function setProjectSetting (instanceId: number | string, key: string, value: string): Promise<ProjectSettingResult> {
  const { data } = await api.put<{ data?: { task_id?: unknown } } | undefined>(`/instances/${instanceId}/settings/${encodeURIComponent(key)}`, { value })
  const taskId = data?.data?.task_id
  return { taskId: typeof taskId === 'number' ? taskId : null }
}

/** `DELETE /instances/{id}/settings/{key}`; `force` (`?force=true`) also tears down what depends on the value. */
export async function deleteProjectSetting (instanceId: number | string, key: string, options: { force?: boolean } = {}): Promise<void> {
  await api.delete(`/instances/${instanceId}/settings/${encodeURIComponent(key)}${options.force ? '?force=true' : ''}`)
}

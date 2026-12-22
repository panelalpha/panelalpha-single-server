import type { EnvRow } from './env-vars'
import { api } from '@/shared/api/client'

// The env-file endpoints of
// an instance. Requests go through the shared client; the `instances` / `projects` segment is rewritten there, so these paths stay as
// legacy writes them. Unlike the `data.data` answers of other advanced pages, these answers are the bare JSON body (`EnvFileController`).

/** `GET .../env-file/meta` answer. */
export interface EnvFileMeta {
  is_git_repo: boolean
  is_dind: boolean
  supports_restart: boolean
  default_env_dir: string | null
  default_env_path: string | null
  app_type: string | null
}

/** `GET .../env-file?path=` answer; `parsed` rows are the `EnvRow` shape from `env-vars.ts`. */
export interface EnvFileContents {
  path: string
  exists: boolean
  contents: string | null
  parsed: EnvRow[]
  /** True when every value reads as the mask (the browser's read); the values come from {@link revealEnvVariable}. */
  masked?: boolean
}

/** `PUT .../env-file` body. `mode` is always `raw` (the table view sends the whole rewritten text); `kv` stays in the type as the API accepts it. */
export interface EnvFileSaveBody {
  path: string
  mode: 'kv' | 'raw'
  contents: string
  restart: boolean
}

/** `PUT .../env-file` answer; `restarted` and `task_id` tell which success message to show. */
export interface EnvFileSaveResult {
  success: boolean
  path: string
  restarted: boolean
  /** The Engine's task that restarts the container: the restart is queued, not done. */
  task_id?: number
}

/** `GET /server-accounts/{hostingId}/instances/{id}/env-file/meta`: the bare JSON body. */
export async function getEnvFileMeta (hostingId: number, instanceId: number | string): Promise<EnvFileMeta> {
  const { data } = await api.get<EnvFileMeta>(`/server-accounts/${hostingId}/instances/${instanceId}/env-file/meta`)
  return data
}

/** `GET /server-accounts/{hostingId}/instances/{id}/env-file` with the file path in `params` (not in the URL). */
export async function getEnvFile (hostingId: number, instanceId: number | string, path: string): Promise<EnvFileContents> {
  const { data } = await api.get<EnvFileContents>(`/server-accounts/${hostingId}/instances/${instanceId}/env-file`, {
    params: { path },
  })
  return data
}

/** `PUT /server-accounts/{hostingId}/instances/{id}/env-file` with the editor body; the answer is the bare JSON body. */
export async function putEnvFile (hostingId: number, instanceId: number | string, body: EnvFileSaveBody): Promise<EnvFileSaveResult> {
  const { data } = await api.put<EnvFileSaveResult>(`/server-accounts/${hostingId}/instances/${instanceId}/env-file`, body)
  return data
}

/** `POST .../env-file/reveal` body: the variable by name, and which of the lines with that name (0-based). */
export interface EnvRevealBody {
  path: string
  key: string
  occurrence: number
}

/** `POST .../env-file/reveal` answer: the one value asked for. */
export interface EnvRevealResult {
  key: string
  value: string
}

/**
 * What the gate asks for: the password, or the authenticator code with two-factor authentication on.
 */
export type EnvConfirmMethod = 'password' | 'code'

/**
 * `POST /server-accounts/{hostingId}/instances/{id}/env-file/reveal`: one value, after a recent confirmation. Without one the answer
 * is 423 with the confirmation method ({@link envConfirmMethod}); every value shown is recorded in the project's log.
 */
export async function revealEnvVariable (hostingId: number, instanceId: number | string, body: EnvRevealBody): Promise<EnvRevealResult> {
  const { data } = await api.post<EnvRevealResult>(`/server-accounts/${hostingId}/instances/${instanceId}/env-file/reveal`, body)
  return data
}

/** `POST /server-accounts/{hostingId}/instances/{id}/env-file/confirm` with the password or the authenticator code. */
export async function confirmEnvFile (hostingId: number, instanceId: number | string, method: EnvConfirmMethod, secret: string): Promise<void> {
  await api.post(`/server-accounts/${hostingId}/instances/${instanceId}/env-file/confirm`, { [method]: secret })
}

/** The confirmation a failed call asks for (its 423), or null for any other failure. */
export function envConfirmMethod (error: unknown): EnvConfirmMethod | null {
  const response = (error as { response?: { status?: unknown, data?: { confirm?: unknown } } } | null | undefined)?.response
  if (response?.status !== 423) {
    return null
  }
  const confirm = response.data?.confirm
  // Any other value is read as `password` (also the set-password value of an older backend), so a different backend value never breaks this client.
  return confirm === 'code' ? 'code' : 'password'
}

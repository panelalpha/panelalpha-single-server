import { api } from '@/shared/api/client'

// The login an app's recipe had the Engine generate ("Access details"). The project payload carries only the pointer
// (`app_credentials`: whether there is one, the login page, the field kinds and whether this user dismissed the popup);
// the values come from `GET /instances/{id}/app-credentials` each time the popup opens, and the panel keeps them nowhere.

export type AppCredentialKind = 'username' | 'email' | 'password'

const KINDS: ReadonlySet<string> = new Set<AppCredentialKind>(['username', 'email', 'password'])

/** `app_credentials` of the project payload: never a value. `revealable`: this user may read the values. */
export interface AppCredentialsPointer {
  available: boolean
  login_url: string | null
  fields: Array<{ kind: AppCredentialKind }>
  revealable: boolean
}

export interface AppCredentialField {
  kind: AppCredentialKind
  /** The environment variable the app reads it from (shown to an API client, not in the UI). */
  name: string
  value: string
}

/** `GET /instances/{id}/app-credentials` → `data`. `note`: why a password is left out and what to use instead. */
export interface AppCredentials {
  available: boolean
  login_url: string | null
  created_at: string | null
  fields: AppCredentialField[]
  note: string | null
}

function isKind (value: unknown): value is AppCredentialKind {
  return typeof value === 'string' && KINDS.has(value)
}

/** A web address only. */
function webUrl (value: unknown): string | null {
  return typeof value === 'string' && /^https?:\/\//i.test(value) ? value : null
}

/**
 * The pointer of a project payload when there is a login and this user may read it (a dismissal is
 * not looked at here); null otherwise, an older panel without the key included.
 */
export function appCredentialsPointer (raw: unknown): AppCredentialsPointer | null {
  if (!raw || typeof raw !== 'object') {
    return null
  }
  const pointer = raw as Record<string, unknown>
  const fields = (Array.isArray(pointer.fields) ? pointer.fields : [])
    .map(field => (field && typeof field === 'object' ? (field as Record<string, unknown>).kind : null))
    .filter(isKind)
    .map(kind => ({ kind }))
  if (pointer.available !== true || pointer.revealable !== true || fields.length === 0) {
    return null
  }
  return { available: true, login_url: webUrl(pointer.login_url), fields, revealable: true }
}

/**
 * The pointer of a project payload when its access details are offered to this user (there is a login, the user may
 * read it and has not ticked "Do not show again"); null otherwise, an older panel without the key included.
 */
export function offeredAppCredentials (raw: unknown): AppCredentialsPointer | null {
  if (raw && typeof raw === 'object' && (raw as Record<string, unknown>).dismissed === true) {
    return null
  }
  return appCredentialsPointer(raw)
}

/** The values, read now. Each call is recorded in the project's activity log. */
export async function revealAppCredentials (instanceId: number | string): Promise<AppCredentials> {
  const { data } = await api.get<{ data: AppCredentials }>(`/instances/${encodeURIComponent(String(instanceId))}/app-credentials`)
  const answer = data.data
  return {
    available: answer.available === true,
    login_url: webUrl(answer.login_url),
    created_at: answer.created_at ?? null,
    fields: (answer.fields ?? []).filter(field => isKind(field.kind) && typeof field.value === 'string'),
    note: typeof answer.note === 'string' && answer.note !== '' ? answer.note : null,
  }
}

/** "Do not show again": the panel stops offering this user the popup on this project, on every device. */
export async function dismissAppCredentials (instanceId: number | string): Promise<void> {
  await api.post(`/instances/${encodeURIComponent(String(instanceId))}/app-credentials/dismiss`)
}

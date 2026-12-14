import { api } from '@/shared/api/client'

// "Refresh thumbnail": `POST /instances/{id}/refresh-thumbnail` with no body queues a new screenshot and answers 202 at once (a
// Lighthouse run can take a minute or more); `GET` on the same path tells where it stands.

/** `pending` while the screenshot is taken, then `done` (the new picture's `screenshot_time`) or `failed` (with a message). */
export type ThumbnailRefreshStatus = 'pending' | 'done' | 'failed'

export interface ThumbnailRefreshState {
  status: ThumbnailRefreshStatus
  screenshot_time: number
  message?: string
}

const STATUSES: ReadonlySet<ThumbnailRefreshStatus> = new Set(['pending', 'done', 'failed'])

function toState (data: unknown): ThumbnailRefreshState {
  const body = (data ?? {}) as Partial<Record<keyof ThumbnailRefreshState, unknown>>
  const status = STATUSES.has(body.status as ThumbnailRefreshStatus) ? body.status as ThumbnailRefreshStatus : 'failed'
  const state: ThumbnailRefreshState = { status, screenshot_time: typeof body.screenshot_time === 'number' ? body.screenshot_time : 0 }
  if (typeof body.message === 'string') {
    state.message = body.message
  }
  return state
}

/** Queues a new screenshot. Errors reject (the caller shows them). */
export async function refreshInstanceThumbnail (id: number): Promise<ThumbnailRefreshState> {
  const response = await api.post(`/instances/${id}/refresh-thumbnail`)
  return toState(response.data)
}

/** Where the queued screenshot stands. Errors reject. */
export async function fetchInstanceThumbnailStatus (id: number): Promise<ThumbnailRefreshState> {
  const response = await api.get(`/instances/${id}/refresh-thumbnail`)
  return toState(response.data)
}

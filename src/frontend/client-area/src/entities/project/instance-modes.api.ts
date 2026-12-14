import { cachedGet, clearCachedGet } from '@/shared/api/cached-get'
import { api } from '@/shared/api/client'

// The maintenance mode and debug mode reads of the instance frame. The answer is cached for the default TTL, like legacy.
// Second consumer: the developer settings screen of an instance (a plain GET, the PUT and the cache clear).

export type InstanceMode = 'debug-mode' | 'maintenance-mode'

interface InstanceModeResponse {
  status: boolean
}

function modeUrl (id: number, mode: InstanceMode): string {
  return `/instances/${id}/wordpress/${mode}`
}

export async function getMaintenanceMode (id: number): Promise<boolean> {
  const { data } = await cachedGet<InstanceModeResponse>(modeUrl(id, 'maintenance-mode'))
  return data.status
}

export async function getDebugMode (id: number): Promise<boolean> {
  const { data } = await cachedGet<InstanceModeResponse>(modeUrl(id, 'debug-mode'))
  return data.status
}

/** How old an answer the developer settings screen takes: the frame's read of the same page load, never an older one. */
export const FRESH_MODE_SECONDS = 5

/**
 * The developer settings screen's read of a mode. Legacy read it without the cache; on the same page load the
 * instance frame reads it too, and two GETs would double every toggle's wait. A read of the last
 * {@link FRESH_MODE_SECONDS} seconds (the frame's, finished or still running) is shared; an older one is fetched again.
 */
export async function getInstanceMode (id: number, mode: InstanceMode): Promise<boolean> {
  const { data } = await cachedGet<InstanceModeResponse>(modeUrl(id, mode), FRESH_MODE_SECONDS)
  return data.status
}

/** `PUT` of a mode: the body is the new status. */
export async function updateInstanceMode (id: number, mode: InstanceMode, status: boolean): Promise<void> {
  await api.put(modeUrl(id, mode), { status })
}

/** Drops the cached answer of a mode, so the frame reads the saved value again. */
export function clearInstanceModeCache (id: number, mode: InstanceMode): void {
  clearCachedGet(modeUrl(id, mode))
}

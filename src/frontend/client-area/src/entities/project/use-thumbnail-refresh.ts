import { getCurrentScope, onScopeDispose, ref } from 'vue'
import { fetchInstanceThumbnailStatus, refreshInstanceThumbnail } from './instance-thumbnail.api'

/** How often the status is asked for while the screenshot is taken. */
export const THUMBNAIL_POLL_INTERVAL_MS = 3000

/** How long the button waits: 60 polls, 3 minutes. The job goes on after it, and the picture appears on the next visit. */
export const THUMBNAIL_POLL_ATTEMPTS = 60

/**
 * `done` with the new picture's time, `failed` with the backend's message, `later` when the polls ran out while the screenshot was
 * still being taken, `stopped` when the component went away first (nothing to show then).
 */
export type ThumbnailRefreshResult
  = | { outcome: 'done', screenshotTime: number }
    | { outcome: 'failed', message?: string }
    | { outcome: 'later' }
    | { outcome: 'stopped' }

/**
 * "Refresh thumbnail": queue the screenshot, then poll its status every {@link THUMBNAIL_POLL_INTERVAL_MS} until it is done or
 * failed, at most {@link THUMBNAIL_POLL_ATTEMPTS} times. `loading` is true meanwhile. The polling stops when the calling component's
 * scope is disposed; the backend job finishes anyway. A request error rejects (the caller shows it).
 */
export function useThumbnailRefresh () {
  const loading = ref(false)
  let disposed = false
  let timer: ReturnType<typeof setTimeout> | null = null
  let wake: (() => void) | null = null

  /** Resolves true after the interval, false when the scope is disposed first. */
  function pause (): Promise<boolean> {
    return new Promise(resolve => {
      wake = () => resolve(false)
      timer = setTimeout(() => {
        timer = null
        wake = null
        resolve(true)
      }, THUMBNAIL_POLL_INTERVAL_MS)
    })
  }

  async function refresh (id: number): Promise<ThumbnailRefreshResult> {
    loading.value = true
    try {
      let state = await refreshInstanceThumbnail(id)
      for (let attempt = 0; state.status === 'pending'; attempt++) {
        if (attempt >= THUMBNAIL_POLL_ATTEMPTS) {
          return { outcome: 'later' }
        }
        if (disposed || !(await pause())) {
          return { outcome: 'stopped' }
        }
        state = await fetchInstanceThumbnailStatus(id)
      }
      if (disposed) {
        return { outcome: 'stopped' }
      }
      return state.status === 'done'
        ? { outcome: 'done', screenshotTime: state.screenshot_time }
        : { outcome: 'failed', message: state.message }
    } catch (error) {
      // A poll that failed after the component went away has no one to tell.
      if (disposed) {
        return { outcome: 'stopped' }
      }
      throw error
    } finally {
      loading.value = false
    }
  }

  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true
      if (timer !== null) {
        clearTimeout(timer)
        timer = null
      }
      wake?.()
      wake = null
    })
  }

  return { loading, refresh }
}

import { ref } from 'vue'

// The boot `GET /home` that failed. Without `/home` the shell has no settings (edition, branding, the signed-in user), so
// legacy mounted a connection-error page instead of the app (`main.js`). Here the guard lets the navigation finish at the
// requested URL and `App.vue` shows `ConnectionErrorView` in place of the shell; Try again loads that URL again.

/** True once `GET /home` failed for a reason other than a signed-out session. */
export const homeConnectionFailed = ref(false)

/**
 * A request that failed offline or with an error status. A 401 is not one: the API client already sends the browser to the
 * login page.
 */
export function isConnectionFailure (error: unknown): boolean {
  return (error as { response?: { status?: number } } | null)?.response?.status !== 401
}

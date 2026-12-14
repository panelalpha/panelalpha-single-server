import type { RouteLocationRaw } from 'vue-router'

export interface LogoutEntrySession {
  remoteAuthCheck: () => Promise<boolean>
  logout: () => Promise<void>
}

/**
 * `/logout` typed or bookmarked. A live session is ended as the user
 * menu's Log out does (`POST /logout`; `session.logout()` clears the session even when the call fails), then the browser
 * goes to `/login`; without a session it goes there straight away. Never throws.
 */
export async function resolveLogoutEntry (session: LogoutEntrySession): Promise<RouteLocationRaw> {
  const loggedIn = await session.remoteAuthCheck().catch(() => false)
  if (loggedIn) {
    try {
      await session.logout()
    } catch {
      // The session is cleared anyway; the login screen follows, as after the menu's Log out.
    }
  }
  return { path: '/login' }
}

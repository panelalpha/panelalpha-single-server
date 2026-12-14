import { describe, expect, it, vi } from 'vitest'
import { resolveLogoutEntry } from './logout-entry'

function session (loggedIn: boolean | Error, logout: () => Promise<void> = async () => {}) {
  return {
    remoteAuthCheck: vi.fn(async () => {
      if (loggedIn instanceof Error) {
        throw loggedIn
      }
      return loggedIn
    }),
    logout: vi.fn(logout),
  }
}

describe('resolveLogoutEntry', () => {
  it('ends a live session, then goes to /login', async () => {
    const live = session(true)
    expect(await resolveLogoutEntry(live)).toEqual({ path: '/login' })
    expect(live.logout).toHaveBeenCalledTimes(1)
  })

  it('goes to /login without a session, with nothing to end', async () => {
    const guest = session(false)
    expect(await resolveLogoutEntry(guest)).toEqual({ path: '/login' })
    expect(guest.logout).not.toHaveBeenCalled()
  })

  it('still goes to /login when the auth check or the logout fails', async () => {
    expect(await resolveLogoutEntry(session(new Error('offline')))).toEqual({ path: '/login' })
    const failing = session(true, async () => {
      throw new Error('500')
    })
    expect(await resolveLogoutEntry(failing)).toEqual({ path: '/login' })
    expect(failing.logout).toHaveBeenCalledTimes(1)
  })
})

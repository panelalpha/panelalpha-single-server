import type * as SessionApi from '@/shared/session/session.api'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getHomeCached } from '@/shared/session/session.api'
import { homeConnectionFailed, isConnectionFailure } from './connection-error'
import { router } from './index'

vi.mock('@/shared/session/session.api', async importOriginal => ({
  ...(await importOriginal<typeof SessionApi>()),
  getHomeCached: vi.fn(),
}))

describe('isConnectionFailure', () => {
  it('is a request without an answer or with an error status, but not a signed-out session', () => {
    expect(isConnectionFailure(new Error('Network Error'))).toBe(true)
    expect(isConnectionFailure({ response: { status: 502 } })).toBe(true)
    expect(isConnectionFailure({ response: { status: 503 } })).toBe(true)
    expect(isConnectionFailure({ response: { status: 401 } })).toBe(false)
  })
})

describe('the boot GET /home', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    homeConnectionFailed.value = false
    vi.mocked(getHomeCached).mockReset()
  })

  it('flags the connection error and stays at the requested URL when the server cannot be reached', async () => {
    vi.mocked(getHomeCached).mockRejectedValue(new Error('Network Error'))

    await router.push('/instances?page=2')

    expect(homeConnectionFailed.value).toBe(true)
    expect(router.currentRoute.value.fullPath).toBe('/instances?page=2')
  })

  it('does the same for a server error', async () => {
    vi.mocked(getHomeCached).mockRejectedValue({ response: { status: 500 } })

    await router.push('/my-account')

    expect(homeConnectionFailed.value).toBe(true)
    expect(router.currentRoute.value.path).toBe('/my-account')
  })

  it('leaves a signed-out session to the auth gate', async () => {
    vi.mocked(getHomeCached).mockRejectedValue({ response: { status: 401 } })

    await router.push('/my-server')

    expect(homeConnectionFailed.value).toBe(false)
    expect(router.currentRoute.value.path).toBe('/login')
  })
})

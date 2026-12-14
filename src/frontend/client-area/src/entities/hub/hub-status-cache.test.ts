import { beforeEach, describe, expect, it } from 'vitest'
import { cachedHubStatus, forgetHubStatus, HUB_STATUS_KEY, rememberHubStatus, usableHubStatus } from './hub-status-cache'

describe('hub-status-cache', () => {
  beforeEach(() => {
    sessionStorage.clear()
  })

  it('keeps and forgets the status in sessionStorage', () => {
    expect(cachedHubStatus()).toBeNull()
    rememberHubStatus({ paired: true, account_name: 'Anna', hub_url: 'https://hub.test', connected_at: null })
    expect(cachedHubStatus()).toEqual({ paired: true, account_name: 'Anna', hub_url: 'https://hub.test', connected_at: null })
    forgetHubStatus()
    expect(cachedHubStatus()).toBeNull()
  })

  it('ignores a kept value that is not a status', () => {
    sessionStorage.setItem(HUB_STATUS_KEY, '{not json')
    expect(cachedHubStatus()).toBeNull()
    sessionStorage.setItem(HUB_STATUS_KEY, JSON.stringify({ account_name: 'Anna' }))
    expect(cachedHubStatus()).toBeNull()
    sessionStorage.setItem(HUB_STATUS_KEY, 'null')
    expect(cachedHubStatus()).toBeNull()
  })

  it('uses the kept status only while /home app.hub_paired agrees, or has not said', () => {
    rememberHubStatus({ paired: true })
    expect(usableHubStatus(true)).toEqual({ paired: true })
    expect(usableHubStatus(undefined)).toEqual({ paired: true })
    expect(usableHubStatus(false)).toBeNull()
  })

  it('works without storage (private mode, some embeds)', () => {
    const refusing = {
      getItem: () => {
        throw new Error('denied')
      },
      setItem: () => {
        throw new Error('denied')
      },
      removeItem: () => {
        throw new Error('denied')
      },
    }
    expect(cachedHubStatus(refusing)).toBeNull()
    expect(() => rememberHubStatus({ paired: true }, refusing)).not.toThrow()
    expect(() => forgetHubStatus(refusing)).not.toThrow()
    expect(usableHubStatus(true, null)).toBeNull()
  })
})

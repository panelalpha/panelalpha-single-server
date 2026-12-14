import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { resolveUnknownAddressRedirect } from './unknown-address-guard'

function home (app: Record<string, unknown> | undefined, user: Record<string, unknown> | null = {}): HomeResponse {
  return { app, user } as HomeResponse
}

const caught = { name: 'error' }
const REDIRECT = { path: '/', replace: true }

describe('resolveUnknownAddressRedirect', () => {
  it.each(['single-server-pro', 'single-server-business', 'multi-server-business'])(
    'leads a signed-in user of %s from any caught address to My Projects',
    edition => {
      expect(resolveUnknownAddressRedirect(caught, home(editionApp(edition)))).toEqual(REDIRECT)
    },
  )

  it('keeps the not-found page on the Community panel and the demo panel, as 1.x did', () => {
    expect(resolveUnknownAddressRedirect(caught, home(editionApp('single-server-community')))).toBeUndefined()
    expect(resolveUnknownAddressRedirect(caught, home(editionApp('single-server-community', { upgrade: false })))).toBeUndefined()
  })

  it('keeps it for a guest on a paid panel (a mistyped address is not answered with the sign-in page)', () => {
    expect(resolveUnknownAddressRedirect(caught, home(editionApp('single-server-pro'), null))).toBeUndefined()
  })

  it('leaves every page the router did not catch alone', () => {
    expect(resolveUnknownAddressRedirect({ name: 'projects' }, home(editionApp('single-server-pro')))).toBeUndefined()
    expect(resolveUnknownAddressRedirect({ name: undefined }, home(editionApp('single-server-pro')))).toBeUndefined()
  })

  it('decides nothing while /home, or its app, is unknown', () => {
    expect(resolveUnknownAddressRedirect(caught, null)).toBeUndefined()
    expect(resolveUnknownAddressRedirect(caught, undefined)).toBeUndefined()
    expect(resolveUnknownAddressRedirect(caught, home(undefined))).toBeUndefined()
  })
})

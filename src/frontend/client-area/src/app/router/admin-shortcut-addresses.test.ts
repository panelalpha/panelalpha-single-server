import type { HomeResponse } from '@/shared/session/session.api'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest'
import { router } from '@/app/router'
import { takeUpgradeRequest } from '@/app/shell/upgrade/upgrade-request'
import { on, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'

/**
 * `/logs`, `/migrations` and `/configuration` are Admin Area pages; the gear menu links them there. This app has no page at those
 * addresses, so they are answered like any other address it has no page for: the not-found page, or My Projects where the edition
 * leads a signed-in user there. Never a teaser, the Upgrade popup or a jump to the Admin Area.
 */
const SHORTCUTS = ['/logs', '/migrations', '/configuration']

const COMMUNITY = 'single-server-community'
const PAID = ['single-server-pro', 'single-server-business', 'multi-server-business']
const ADMIN_URL = 'https://panel.example:8443'

function home (edition: string, signedIn: boolean): HomeResponse {
  const community = edition === COMMUNITY
  return {
    app: editionApp(edition, community ? { upgrade: true } : { admin_area: true }),
    user: signedIn ? { email: 'client@example.com', services: [] } : null,
    ...(signedIn && !community ? { admin: { app_url: ADMIN_URL } } : {}),
  } as unknown as HomeResponse
}

let visits = 0

/** The built router with its guards: where the visit lands, and whether anything tried to sell or leave. */
async function visit (panelHome: HomeResponse, address: string) {
  setActivePinia(createPinia())
  const session = useSessionStore()
  session.hydrateHome(panelHome)
  vi.spyOn(session, 'refreshServices').mockResolvedValue()
  const assign = vi.fn()
  vi.stubGlobal('location', { ...window.location, assign })
  visits += 1
  await router.push(`/reset-${visits}`)
  resetAppEvents()
  takeUpgradeRequest()
  const asked: string[] = []
  on('pro-feature-open', key => {
    asked.push(`teaser:${key}`)
  })

  await router.push(address)

  if (takeUpgradeRequest()) {
    asked.push('upgrade-request')
  }
  return { name: router.currentRoute.value.name, asked, left: assign.mock.calls.length > 0 }
}

// The first visit of My Projects loads its page chunks, which can take longer than one test's time limit on a busy machine.
beforeAll(async () => {
  await visit(home(COMMUNITY, true), '/projects')
}, 60_000)

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('the Admin Area shortcut addresses in the Client Area', () => {
  describe.each(SHORTCUTS)('%s', address => {
    it.each([COMMUNITY, ...PAID])('shows the not-found page to a guest on %s', async edition => {
      expect(await visit(home(edition, false), address)).toEqual({ name: 'error', asked: [], left: false })
    })

    it('shows the not-found page to a signed-in Community user, with no teaser and no Upgrade popup', async () => {
      expect(await visit(home(COMMUNITY, true), address)).toEqual({ name: 'error', asked: [], left: false })
    })

    it.each(PAID)('leads a signed-in user on %s to My Projects, without leaving for the Admin Area', async edition => {
      expect(await visit(home(edition, true), address)).toEqual({ name: 'projects', asked: [], left: false })
    })
  })
})

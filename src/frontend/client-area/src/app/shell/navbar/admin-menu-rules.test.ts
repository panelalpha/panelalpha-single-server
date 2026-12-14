import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import {
  adminAppUrl,
  adminAreaMode,
  adminHasBadge,
  adminSignInNeeded,
} from './admin-menu-rules'

const DEFAULT_ADMIN = { app_url: 'https://admin.example.com' }

/**
 * A `/home` whose server answers `admin_area` (the panel's own administrator: the default user of a single-server panel with an
 * Admin Area), with the Admin Area's address in `admin`.
 */
function home ({ adminArea = true, singleServer = {}, edition = 'single-server-pro', admin = DEFAULT_ADMIN as unknown }: {
  adminArea?: boolean
  singleServer?: Record<string, unknown>
  edition?: string
  admin?: unknown
} = {}): HomeResponse {
  return {
    app: { ...editionApp(edition, { admin_area: adminArea }), single_server: { active: true, ...singleServer } },
    user: { email: 'a@b.c' },
    ...(admin === null ? {} : { admin }),
  } as HomeResponse
}

describe('adminSignInNeeded', () => {
  it('is true for the panel\'s own user without an admin in the session', () => {
    expect(adminSignInNeeded(home({ admin: null }))).toBe(true)
  })

  it('is false with the address, or without admin_area', () => {
    expect(adminSignInNeeded(home())).toBe(false)
    expect(adminSignInNeeded(home({ adminArea: false, admin: null }))).toBe(false)
    expect(adminSignInNeeded(home({ edition: 'single-server-community', adminArea: false, admin: null }))).toBe(false)
  })
})

describe('adminAppUrl', () => {
  it('is admin.app_url where /home offers the Admin Area (admin_area)', () => {
    expect(adminAppUrl(home())).toBe('https://admin.example.com')
  })

  it('is null without admin_area, without a capability map, or without the address', () => {
    expect(adminAppUrl(home({ adminArea: false }))).toBeNull()
    expect(adminAppUrl({ app: {}, user: {}, admin: DEFAULT_ADMIN } as HomeResponse)).toBeNull()
    expect(adminAppUrl(home({ admin: null }))).toBeNull()
  })

  it('follows the capability on each panel of the matrix: Community, a client of a paid panel, multi-server, demo', () => {
    for (const edition of ['single-server-community', 'single-server-pro', 'single-server-business', 'multi-server-business']) {
      expect(adminAppUrl({ app: editionApp(edition), user: {}, admin: DEFAULT_ADMIN } as HomeResponse)).toBeNull()
    }
    expect(adminAppUrl({ app: editionApp('single-server-community', { upgrade: false }), user: {}, admin: DEFAULT_ADMIN } as HomeResponse)).toBeNull()
  })
})

describe('without admin_area', () => {
  it('has no app url', () => {
    const off = home({ adminArea: false, edition: 'single-server-community' })
    expect(adminAppUrl(off)).toBeNull()
  })
})

describe('adminHasBadge', () => {
  it('shows the dot for running tasks or uncompleted imports', () => {
    expect(adminHasBadge(home())).toBe(false)
    expect(adminHasBadge(home({ singleServer: { has_running_tasks: true } }))).toBe(true)
    expect(adminHasBadge(home({ singleServer: { has_uncompleted_imports: true } }))).toBe(true)
  })
})

describe('adminAreaMode', () => {
  const mode = (app: unknown) => adminAreaMode({ app, user: {}, admin: DEFAULT_ADMIN } as HomeResponse)

  it('is locked on the Community panel, where Upgrade is offered but not the Admin Area', () => {
    expect(mode(editionApp('single-server-community'))).toBe('locked')
  })

  it('is none on the demo panel (no Upgrade)', () => {
    expect(mode(editionApp('single-server-community', { upgrade: false }))).toBeNull()
  })

  it('is full for the administrator of a Pro or Business single-server panel', () => {
    expect(mode(editionApp('single-server-pro', { admin_area: true }))).toBe('full')
    expect(mode(editionApp('single-server-business', { admin_area: true }))).toBe('full')
  })

  it('is none for a client of a paid panel', () => {
    expect(mode(editionApp('single-server-pro'))).toBeNull()
    expect(mode(editionApp('multi-server-business'))).toBeNull()
  })

  it('is full when admin_area and upgrade are both on', () => {
    expect(mode(editionApp('single-server-community', { admin_area: true, upgrade: true }))).toBe('full')
  })

  it('is none without a capability map', () => {
    expect(adminAreaMode(null)).toBeNull()
    expect(adminAreaMode({ app: {}, user: {} } as HomeResponse)).toBeNull()
  })
})

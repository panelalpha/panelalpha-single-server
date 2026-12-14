import { describe, expect, it } from 'vitest'
import { capabilities, capability, NO_CAPABILITIES } from './capabilities'
import { COMMUNITY_CAPABILITIES, DEMO_CAPABILITIES, editionApp, MULTI_SERVER_CAPABILITIES, SINGLE_SERVER_CAPABILITIES } from './capabilities.fixtures'

describe('capabilities', () => {
  it('is every capability off while /home is unknown or sends no map', () => {
    for (const home of [null, undefined, {}, { app: null }, { app: {} }, { app: { capabilities: null } }, { app: { capabilities: 'all' } }, { app: { capabilities: ['preview'] } }]) {
      expect(capabilities(home)).toEqual(NO_CAPABILITIES)
    }
    expect(NO_CAPABILITIES).toMatchObject({ settings: [], connect_ai: false, hosting_sections: [], preview: false, open_project: false })
  })

  it.each([
    ['Community', COMMUNITY_CAPABILITIES],
    ['a demo Community panel', DEMO_CAPABILITIES],
    ['a single-server panel with an Admin Area (Pro, Business)', SINGLE_SERVER_CAPABILITIES],
    ['Multi', MULTI_SERVER_CAPABILITIES],
  ])('reads the map the backend sends as it is: %s', (_name, sent) => {
    expect(capabilities({ app: { capabilities: sent } })).toEqual(sent)
  })

  it('never reads the edition name: the same map gives the same answer under any name, and a name alone gives nothing', () => {
    for (const edition of ['single-server-community', 'single-server-pro', 'multi-server-business', 'multi', 'something-new']) {
      expect(capabilities({ app: { edition, capabilities: MULTI_SERVER_CAPABILITIES } } as never)).toEqual(MULTI_SERVER_CAPABILITIES)
      expect(capabilities({ app: { edition } } as never)).toEqual(NO_CAPABILITIES)
    }
  })

  it('takes only a strict true for a switch', () => {
    const sent = { ...COMMUNITY_CAPABILITIES, preview: 1, upgrade: 'yes', tasks_page: null, open_project: undefined }
    expect(capabilities({ app: { capabilities: sent } })).toMatchObject({ preview: false, upgrade: false, tasks_page: false, open_project: false })
  })

  it('reads the lists as lists of strings, and anything else as empty', () => {
    expect(capability({ app: { capabilities: { settings: ['general', 3, null, 'api'] } } }, 'settings')).toEqual(['general', 'api'])
    expect(capability({ app: { capabilities: { settings: 'general' } } }, 'settings')).toEqual([])
    expect(capability({ app: { capabilities: { hosting_sections: true } } }, 'hosting_sections')).toEqual([])
  })

  it('reads connect_ai as off or as its two switches', () => {
    const read = (value: unknown) => capability({ app: { capabilities: { connect_ai: value } } }, 'connect_ai')
    expect(read(false)).toBe(false)
    expect(read(undefined)).toBe(false)
    expect(read(true)).toBe(false)
    expect(read({})).toEqual({ oauth: false, commands: false })
    expect(read({ oauth: true, commands: 1 })).toEqual({ oauth: true, commands: false })
  })

  it('reads the named choices, falling back to the one that offers less', () => {
    const read = (sent: Record<string, unknown>) => capabilities({ app: { capabilities: sent } })
    expect(read({ help: 'community' }).help).toBe('community')
    expect(read({ help: 'support' }).help).toBe('support')
    expect(read({ help: false }).help).toBe(false)
    expect(read({ help: 'discord' }).help).toBe(false)
    expect(read({}).help).toBe(false)
    expect(read({ admin_sso: 'direct' }).admin_sso).toBe('direct')
    expect(read({ admin_sso: 'popup' }).admin_sso).toBe('dialog')
    expect(read({ account_api: 'owner' }).account_api).toBe('owner')
    expect(read({ account_api: 'user' }).account_api).toBe('user')
    expect(read({ account_api: true }).account_api).toBe(false)
    expect(read({ api_page: true }).account_api).toBe(false)
    expect(read({ backups: { plan_limits: true } }).backups).toEqual({ plan_limits: true, store_setup: false })
    expect(read({ backups: true }).backups).toEqual({ plan_limits: false, store_setup: false })
  })
})

describe('the capability fixtures (the maps the backend sends)', () => {
  it('give every edition the Community layout', () => {
    const layout = ['open_project', 'admin_sso', 'preview', 'drag_drop_deploy', 'hosting_sections', 'ssl_live_updates', 'loading_speed'] as const
    for (const edition of ['single-server-pro', 'single-server-business', 'multi-server-business']) {
      for (const name of layout) {
        expect(editionApp(edition).capabilities[name], `${edition}: ${name}`).toEqual(COMMUNITY_CAPABILITIES[name])
      }
    }
  })

  it('keep the hosting sections inside the project in every edition', () => {
    expect(MULTI_SERVER_CAPABILITIES.hosting_sections).toEqual(['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers'])
  })

  it('refuse an edition without a fixture and apply overrides', () => {
    expect(() => editionApp('enterprise')).toThrow(/No capability fixture/)
    expect(editionApp('single-server-pro', { admin_area: true }).capabilities.admin_area).toBe(true)
    expect(editionApp('single-server-pro').capabilities.admin_area).toBe(false)
  })
})

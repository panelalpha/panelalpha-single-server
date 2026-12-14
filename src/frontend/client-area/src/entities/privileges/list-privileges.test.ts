import { describe, expect, it } from 'vitest'
import { listPrivileges, listPrivilegesGroup, visiblePrivileges } from './list-privileges'
import { PRIVILEGES } from './privileges'

const t = (key: string) => key

describe('listPrivileges', () => {
  it('lists the keys with their group and the privileges.list.<key> text', () => {
    const list = listPrivileges(t)

    expect(list[0]).toEqual({ key: 'general.manage_labels', group: 'general', text: 'privileges.list.general.manage_labels' })
    expect(list.find(item => item.key === 'wordpress.clear_cache')?.group).toBe('wordpress')
    expect(list.find(item => item.key === 'hosting.manage_dns')?.group).toBe('hosting')
  })

  // One list in every edition, Multi included (the v1 backend grants one privilege set).
  it('lists the keys the v1 backend grants, without the old app\'s CDN', () => {
    const keys = listPrivileges(t).map(item => item.key)

    expect(keys).toContain(PRIVILEGES.REDEPLOY)
    expect(keys).toContain(PRIVILEGES.MANAGE_CONTAINERS)
    expect(keys).toContain(PRIVILEGES.MANAGE_ENV_FILE)
    expect(keys).toContain(PRIVILEGES.COPY_INSTANCE)
    expect(keys).not.toContain(PRIVILEGES.MANAGE_CDN)
  })

  // The legacy app's share dialog offered both (`privileges/constants.js:12`, :36), so a custom role can be given them.
  it('offers the Security and report provider privileges', () => {
    const keys = listPrivileges(t).map(item => item.key)
    expect(keys).toContain(PRIVILEGES.MANAGE_SECURITY)
    expect(keys).toContain(PRIVILEGES.MANAGE_REPORTING)
  })

  it('has 53 keys and offers neither Edge Cache nor Control Panel SSO', () => {
    const keys = listPrivileges(t).map(item => item.key)
    expect(keys).toHaveLength(53)
    expect(keys).not.toContain(PRIVILEGES.MANAGE_EDGE_CACHE)
    expect(keys).not.toContain(PRIVILEGES.CONTROL_PANEL_SSO)
  })

  it('has no duplicate key', () => {
    const keys = listPrivileges(t).map(item => item.key)
    expect(new Set(keys).size).toBe(keys.length)
  })
})

describe('visiblePrivileges', () => {
  const list = listPrivileges(t)

  it('keeps the list as it is for a WordPress project', () => {
    expect(visiblePrivileges(list, true)).toEqual(list)
  })

  it('removes every WordPress item otherwise and leaves General and Hosting', () => {
    const result = visiblePrivileges(list, false)
    expect(result.some(item => item.key.startsWith('wordpress.'))).toBe(false)
    expect(result).toEqual(list.filter(item => item.group !== 'wordpress'))
  })

  it('keeps a saved WordPress item, in order', () => {
    const result = visiblePrivileges(list, false, ['wordpress.manage_backups'])
    expect(result.filter(item => item.group === 'wordpress').map(item => item.key)).toEqual(['wordpress.manage_backups'])
    expect(result).toHaveLength(list.filter(item => item.group !== 'wordpress').length + 1)
  })

  it('adds nothing for a saved key that is not in the list', () => {
    expect(visiblePrivileges(list, false, ['wordpress.manage_edge_cache'])).toEqual(visiblePrivileges(list, false))
  })
})

describe('listPrivilegesGroup', () => {
  it('has the three groups and the description of hosting only', () => {
    expect(listPrivilegesGroup(t)).toEqual([
      { key: 'general', text: 'privileges.group.general' },
      { key: 'wordpress', text: 'privileges.group.wordpress' },
      { key: 'hosting', text: 'privileges.group.hosting.title', description: 'privileges.group.hosting.description' },
    ])
  })
})

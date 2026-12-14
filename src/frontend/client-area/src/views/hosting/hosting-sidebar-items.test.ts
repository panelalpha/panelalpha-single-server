import { describe, expect, it } from 'vitest'
import { hasTabForPath, sftpPageType, sidebarItems } from '@/entities/hosting-account/hosting-sidebar-items'
import { makeService } from './hosting.fixtures'

const all = [
  'hosting.manage_domains',
  'hosting.manage_ftp',
  'hosting.manage_sftp',
  'hosting.manage_mysql',
  'hosting.manage_cron',
  'hosting.manage_file_manager',
  'hosting.manage_dns',
  'hosting.manage_email',
  'hosting.manage_containers',
]
const keys = (items: ReturnType<typeof sidebarItems>) => items.map(item => item.key)
// The pages the backend offers (`user.hosting.pages`), here with DNS and e-mail servers on the user's services: a panel that is one
// server (Community, Pro, Business) has Usage, a multi-server panel does not.
const SERVER_PAGES = ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders']
const MULTI_PAGES = ['containers', 'dns', 'email-addresses', 'email-forwarders']
const server = { emailRecordsDot: false, pages: SERVER_PAGES }
const multi = { emailRecordsDot: false, pages: MULTI_PAGES }
const fullService = () => makeService({ privileges: all, dns_server_enabled: true, email_server_enabled: true, plan_settings: { dns_management_enabled: true } })

describe('sidebarItems', () => {
  it('lists only Usage without DNS or e-mail, also with full privileges', () => {
    const full = makeService({
      privileges: all.filter(privilege => privilege !== 'hosting.manage_dns' && privilege !== 'hosting.manage_email'),
      dns_server_enabled: false,
      email_server_enabled: false,
    })
    const context = { ...server, emailRecordsDot: true }
    expect(sidebarItems(makeService({ privileges: [] }), context)).toEqual([
      { key: 'usage', to: '/my-server', titleKey: 'heading.hosting.usage.title', group: 'manage' },
    ])
    expect(sidebarItems(full, context)).toEqual([
      { key: 'usage', to: '/my-server', titleKey: 'heading.hosting.usage.title', group: 'manage' },
    ])
  })

  it('adds the DNS page to Usage with a DNS server, the privilege and plan DNS management', () => {
    const service = makeService({
      privileges: ['hosting.manage_dns'],
      dns_server_enabled: true,
      plan_settings: { dns_management_enabled: true },
    })
    expect(keys(sidebarItems(service, server))).toEqual(['usage', 'dns'])
  })

  it('adds the e-mail pages to Usage, the dot on Email Addresses only', () => {
    const service = makeService({ privileges: ['hosting.manage_email'], email_server_enabled: true })
    const items = sidebarItems(service, { ...server, emailRecordsDot: true })
    expect(keys(items)).toEqual(['usage', 'email-addresses', 'email-forwarders'])
    expect(items.filter(item => item.group === 'email').map(item => item.key)).toEqual(['email-addresses', 'email-forwarders'])
    expect(items.find(item => item.key === 'email-addresses')?.showDot).toBe(true)
    expect(items.find(item => item.key === 'email-forwarders')?.showDot).toBeUndefined()
  })

  it('keeps the order and the groups: Usage, DNS, then the e-mail pages', () => {
    const items = sidebarItems(fullService(), server)

    expect(keys(items)).toEqual(['usage', 'dns', 'email-addresses', 'email-forwarders'])
    expect(items.filter(item => item.group === 'email').map(item => item.key)).toEqual(['email-addresses', 'email-forwarders'])
  })

  it('DNS needs the DNS server, the privilege and plan DNS management', () => {
    const base = makeService({ privileges: ['hosting.manage_dns'], dns_server_enabled: true, plan_settings: { dns_management_enabled: true } })
    expect(keys(sidebarItems(base, server))).toContain('dns')
    expect(keys(sidebarItems({ ...base, dns_server_enabled: false }, server))).not.toContain('dns')
    expect(keys(sidebarItems({ ...base, plan_settings: {} }, server))).not.toContain('dns')
    expect(keys(sidebarItems({ ...base, privileges: [] }, server))).not.toContain('dns')
  })

  // The same frame everywhere: what differs between panels is the list of pages the backend offers.
  it.each([
    ['Community (no DNS or e-mail servers)', ['usage', 'containers'], ['usage']],
    ['Pro / Single Server Business with DNS and e-mail', SERVER_PAGES, ['usage', 'dns', 'email-addresses', 'email-forwarders']],
    ['Multi with DNS and e-mail: no Usage', MULTI_PAGES, ['dns', 'email-addresses', 'email-forwarders']],
    ['Multi without DNS or e-mail: nothing to list', ['containers'], []],
    ['nothing offered', [], []],
  ])('lists only the pages the backend offers: %s', (_name, pages, expected) => {
    // Whatever the selected service says: it has every privilege and both servers.
    expect(keys(sidebarItems(fullService(), { emailRecordsDot: false, pages }))).toEqual(expected)
  })

  it('never lists Containers (the page opens by its address), nor the sections that live in a project\'s Advanced tab', () => {
    const everything = [...SERVER_PAGES, 'summary', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'file-manager']
    const listed = keys(sidebarItems(fullService(), { emailRecordsDot: false, pages: everything }))
    expect(listed).toEqual(['usage', 'dns', 'email-addresses', 'email-forwarders'])
  })

  it('titles the SFTP page SSH when the plan allows SSH access', () => {
    const base = makeService({ privileges: ['hosting.manage_sftp'] })
    expect(sftpPageType(base)).toBe('sftp')
    expect(sftpPageType({ ...base, plan_settings: { default_ssh_access_enabled: true } })).toBe('ssh')
    expect(sftpPageType({ ...base, plan_settings: { allow_user_enable_ssh_access: true } })).toBe('ssh')
  })

  it('finds a tab for the route or its subpath, and none for a route without one', () => {
    const usageOnly = sidebarItems(makeService({ privileges: [] }), server)
    const email = sidebarItems(makeService({ privileges: ['hosting.manage_email'], email_server_enabled: true }), multi)

    expect(hasTabForPath(usageOnly, '/my-server')).toBe(true)
    expect(hasTabForPath(usageOnly, '/hosting/ftp')).toBe(false)
    expect(hasTabForPath(usageOnly, '/hosting/containers')).toBe(false)
    expect(hasTabForPath(email, '/hosting/email-addresses/12')).toBe(true)
    expect(hasTabForPath(email, '/my-server')).toBe(false)
    expect(hasTabForPath(email, '/hosting/cron')).toBe(false)
  })
})

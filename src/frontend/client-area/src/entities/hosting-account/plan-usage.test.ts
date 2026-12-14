import { describe, expect, it } from 'vitest'
import { buildPlanUsage, buildPlanUsageHeader, formatAmount, formatBytesOrInfinity, isRowVisible, LEVEL_COLORS, usageLevel, usedPercent } from './plan-usage'

const GB = 1024 ** 3
const MB = 1024 ** 2

describe('formatters', () => {
  it('shows null (no limit) as ∞ and formats anything else', () => {
    expect(formatBytesOrInfinity(null)).toBe('∞')
    expect(formatBytesOrInfinity(GB)).toBe('1 GB')
    expect(formatBytesOrInfinity(1.5 * GB)).toBe('1.5 GB')
    expect(formatBytesOrInfinity(600 * MB)).toBe('600 MB')
    expect(formatBytesOrInfinity(0)).toBe('0 B')
    expect(formatAmount(null)).toBe('∞')
    expect(formatAmount(5)).toBe(5)
    expect(formatAmount(0)).toBe(0)
  })
})

describe('buildPlanUsageHeader', () => {
  const usage = {
    disk_usage: { usage: GB, maximum: 5 * GB },
    email_storage: { usage: MB, maximum: GB },
    email_accounts: { usage: 3, maximum: null },
  }

  it('starts with the disk tile', () => {
    expect(buildPlanUsageHeader(usage, {})).toEqual([
      { title: 'disk', icon: 'diskspaceIcon', available: 5 * GB, availableText: '5 GB', value: GB, valueText: '1 GB' },
    ])
  })

  it('uses the e-mail storage when supported, also when the account count is supported', () => {
    const header = buildPlanUsageHeader(usage, { email_storage: true, email_accounts: true })
    expect(header).toHaveLength(2)
    expect(header[1]).toEqual({ title: 'email', icon: 'emailaccountsIcon', available: GB, availableText: '1 GB', value: MB, valueText: '1 MB' })
  })

  it('falls back to the e-mail account count, with ∞ for no limit', () => {
    const header = buildPlanUsageHeader(usage, { email_accounts: true })
    expect(header[1]).toEqual({ title: 'email', icon: 'emailaccountsIcon', available: null, availableText: '∞', value: 3, valueText: '3' })
  })

  it('has no e-mail tile when neither e-mail metric is supported', () => {
    expect(buildPlanUsageHeader(usage, { email_storage: false, email_accounts: false })).toHaveLength(1)
  })

  it('leaves the account count out on request, but keeps the storage', () => {
    expect(buildPlanUsageHeader(usage, { email_accounts: true }, { emailAccounts: false })).toHaveLength(1)
    expect(buildPlanUsageHeader(usage, { email_storage: true, email_accounts: true }, { emailAccounts: false })[1]).toMatchObject({ title: 'email', value: MB })
  })

  it('shows an unlimited disk as ∞', () => {
    expect(buildPlanUsageHeader({ disk_usage: { usage: 10, maximum: null } }, {})[0]).toMatchObject({ available: null, availableText: '∞' })
  })
})

describe('buildPlanUsage', () => {
  const usage = {
    bandwidth: { usage: 2 * GB, maximum: 100 * GB },
    ftp_accounts: { usage: 1, maximum: 10 },
    sftp_accounts: { usage: 0, maximum: null },
    mysql_databases: { usage: 2, maximum: 20 },
    addon_domains: { usage: 1, maximum: 5 },
    subdomains: { usage: 2, maximum: null },
    aliases: { usage: 0, maximum: null },
    email_accounts: { usage: 4, maximum: 50 },
    email_storage: { usage: 600 * MB, maximum: null },
  }
  const all = Object.fromEntries(Object.keys(usage).map(key => [key, true]))

  it('gives no rows without usage', () => {
    expect(buildPlanUsage({}, all)).toEqual([])
  })

  it('lists the supported metrics in the legacy order', () => {
    expect(buildPlanUsage(usage, all).map(row => row.name)).toEqual(['bandwidth', 'ftp', 'sftp', 'mysql', 'addonDomains', 'subdomains', 'aliases', 'email', 'email_storage'])
  })

  it('skips metrics that are not supported', () => {
    expect(buildPlanUsage(usage, { bandwidth: true, ftp_accounts: false, mysql_databases: true }).map(row => row.name)).toEqual(['bandwidth', 'mysql'])
  })

  it('formats byte rows as sizes and count rows as numbers', () => {
    const rows = Object.fromEntries(buildPlanUsage(usage, all).map(row => [row.name, row]))
    expect(rows.bandwidth).toMatchObject({ value: 2 * GB, valueText: '2 GB', maxValue: 100 * GB, maxValueText: '100 GB' })
    expect(rows.ftp).toMatchObject({ value: 1, valueText: 1, maxValue: 10, maxValueText: 10, privilege: 'hosting.manage_ftp' })
    expect(rows.email_storage).toMatchObject({ value: 600 * MB, valueText: '600 MB', maxValueText: '∞', privilege: 'hosting.manage_email' })
    expect(rows.email).toMatchObject({ value: 4, valueText: 4, maxValue: 50, maxValueText: 50, privilege: 'hosting.manage_email' })
  })

  it('shows no limit as ∞ with a NaN maximum', () => {
    const sftp = buildPlanUsage(usage, all).find(row => row.name === 'sftp')!
    expect(sftp.maxValueText).toBe('∞')
    expect(sftp.maxValue).toBeNaN()
  })

  it('links a row only to a page the frame lists', () => {
    const linkable = ['/my-server', '/hosting/email-addresses']
    const urls = Object.fromEntries(buildPlanUsage(usage, all, linkable).map(row => [row.name, row.url]))
    expect(urls).toEqual({
      bandwidth: undefined,
      ftp: undefined,
      sftp: undefined,
      mysql: undefined,
      addonDomains: undefined,
      subdomains: undefined,
      aliases: undefined,
      email: '/hosting/email-addresses',
      email_storage: '/hosting/email-addresses',
    })
    expect(buildPlanUsage(usage, all).every(row => row.url === undefined)).toBe(true)
  })

  it('shows a row only with its privilege on the service, bandwidth always', () => {
    const rows = buildPlanUsage(usage, all)
    expect(rows.filter(row => isRowVisible(row, { privileges: ['hosting.manage_ftp'] })).map(row => row.name)).toEqual(['bandwidth', 'ftp'])
    expect(rows.filter(row => isRowVisible(row, { privileges: ['hosting.manage_email'] })).map(row => row.name)).toEqual(['bandwidth', 'email', 'email_storage'])
    expect(rows.filter(row => isRowVisible(row, {})).map(row => row.name)).toEqual(['bandwidth'])
  })
})

describe('usedPercent', () => {
  it('rounds the percentage up', () => {
    expect(usedPercent(1, 3)).toBe(34)
    expect(usedPercent(GB, 5 * GB)).toBe(20)
  })

  it('is Infinity or NaN without a usable limit (the tile then shows an icon)', () => {
    expect(usedPercent(5, null)).toBe(Infinity)
    expect(usedPercent(0, null)).toBeNaN()
    expect(usedPercent(5, 0)).toBe(Infinity)
  })
})

describe('usageLevel', () => {
  it('has no level without a limit', () => {
    expect(usageLevel(5, null)).toBe('none')
    expect(usageLevel(5, Number.NaN)).toBe('none')
  })

  it('is normal under 80 %, near from 80 % and full at the limit', () => {
    expect(usageLevel(0, 10)).toBe('normal')
    expect(usageLevel(79, 100)).toBe('normal')
    expect(usageLevel(80, 100)).toBe('near')
    expect(usageLevel(99, 100)).toBe('near')
    expect(usageLevel(100, 100)).toBe('full')
    expect(usageLevel(120, 100)).toBe('full')
  })

  it('reads nothing used of a zero limit as normal, anything used as full', () => {
    expect(usageLevel(0, 0)).toBe('normal')
    expect(usageLevel(1, 0)).toBe('full')
  })

  it('maps the levels to the theme colours', () => {
    expect(LEVEL_COLORS).toEqual({ none: undefined, normal: 'success', near: 'warning', full: 'error' })
  })
})

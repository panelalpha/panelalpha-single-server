import { describe, expect, it } from 'vitest'
import {
  availableDiskSpace,
  hideDiskUsage,
  inPanelAlphaOnlineZone,
  isStagingBillable,
  isValidDomain,
  loadDomainParser,
  needsDomainParser,
  retryDomainParts,
  stagingDomainParts,
  stagingOnSeparateAccount,
  uploadsDirUsage,
  wpDiskUsage,
} from './create-staging'

const MB = 1024 ** 2

describe('stagingDomainParts', () => {
  it('defaults to staging.<domain> under the instance domain', () => {
    expect(stagingDomainParts({ domain: 'acme.com', plan_settings: { domain_for_staging: { type: 'same_domain' } } })).toEqual({
      allowAnyDomain: false,
      subdomain: 'staging',
      parentDomain: 'acme.com',
      suffix: '.',
      domain: 'staging.acme.com',
      assignedByEngine: false,
    })
  })

  it('lets the Engine name the copy of a site on panelalpha.online, where a typed name would not answer', () => {
    expect(stagingDomainParts({ domain: 'shop.panelalpha.online', plan_settings: { domain_for_staging: { type: 'same_domain' } } })).toEqual({
      allowAnyDomain: false,
      subdomain: '',
      parentDomain: 'shop.panelalpha.online',
      suffix: '',
      domain: '',
      assignedByEngine: true,
    })
  })

  it('does the same under a fixed panelalpha.online base', () => {
    const parts = stagingDomainParts({ domain: 'acme.com', plan_settings: { domain_for_staging: { type: 'fixed_subdomain', fixed_domain: 'panelalpha.online' } } })
    expect(parts.assignedByEngine).toBe(true)
    expect(parts.domain).toBe('')
  })

  it('keeps the typed domain for an any_domain plan on panelalpha.online, where the API refuses it', () => {
    expect(stagingDomainParts({ domain: 'shop.panelalpha.online', plan_settings: { domain_for_staging: { type: 'any_domain' } } }).assignedByEngine).toBe(false)
  })

  it('uses the fixed domain of a fixed_subdomain plan as the parent', () => {
    const parts = stagingDomainParts({ domain: 'acme.com', plan_settings: { domain_for_staging: { type: 'fixed_subdomain', fixed_domain: 'sites.host.io' } } })
    expect(parts.parentDomain).toBe('sites.host.io')
    expect(parts.domain).toBe('acme-com.sites.host.io')
  })

  it('names a fixed_subdomain copy after the live domain, so two projects on the fixed domain do not collide', () => {
    const fixed = { domain_for_staging: { type: 'fixed_subdomain', fixed_domain: 'sites.host.io' } }
    const shop = stagingDomainParts({ domain: 'shop.acme.com', plan_settings: fixed })
    const blog = stagingDomainParts({ domain: 'blog.acme.com', plan_settings: fixed })
    expect(shop.subdomain).toBe('shop-acme-com')
    expect(blog.subdomain).toBe('blog-acme-com')
    expect(shop.domain).not.toBe(blog.domain)
  })

  it('keeps the fixed_subdomain label within 63 characters and without a trailing dash', () => {
    const fixed = { domain_for_staging: { type: 'fixed_subdomain', fixed_domain: 'sites.host.io' } }
    const label = stagingDomainParts({ domain: `${'a'.repeat(62)}.example.com`, plan_settings: fixed }).subdomain
    expect(label).toBe('a'.repeat(62))
    expect(stagingDomainParts({ domain: '', plan_settings: fixed }).subdomain).toBe('staging')
  })

  it('allows any domain for an any_domain plan', () => {
    expect(stagingDomainParts({ domain: 'acme.com', plan_settings: { domain_for_staging: { type: 'any_domain' } } }).allowAnyDomain).toBe(true)
  })

  it('needs the suffix list only when nested subdomains are converted, and keeps the dot until it is loaded', () => {
    const settings = { domain_for_staging: { type: 'same_domain' }, convert_nested_subdomains_for_staging: true }
    expect(needsDomainParser({ plan_settings: settings })).toBe(true)
    expect(needsDomainParser({ plan_settings: { domain_for_staging: { type: 'same_domain' } } })).toBe(false)
    expect(stagingDomainParts({ domain: 'blog.acme.com', plan_settings: settings }).suffix).toBe('.')
  })

  it('joins with a dash when nested subdomains are converted and the domain has a subdomain', async () => {
    await loadDomainParser()
    const settings = { domain_for_staging: { type: 'same_domain' }, convert_nested_subdomains_for_staging: true }
    expect(stagingDomainParts({ domain: 'blog.acme.com', plan_settings: settings }).suffix).toBe('-')
    expect(stagingDomainParts({ domain: 'blog.acme.com', plan_settings: settings }).domain).toBe('staging-blog.acme.com')
  })

  it('keeps the dot without the conversion flag', () => {
    expect(stagingDomainParts({ domain: 'blog.acme.com', plan_settings: { domain_for_staging: { type: 'same_domain' } } }).suffix).toBe('.')
  })
})

describe('settings flags', () => {
  it('reads separate accounts and billing from server_settings', () => {
    expect(stagingOnSeparateAccount({ server_settings: { force_separate_accounts: true } })).toBe(true)
    expect(isStagingBillable({ server_settings: { is_staging_billable: true } })).toBe(true)
    expect(isStagingBillable({})).toBe(false)
  })

  it('hides the disk block for separate accounts and (app-lite) for custom projects', () => {
    expect(hideDiskUsage({ server_settings: { force_separate_accounts: true } })).toBe(true)
    expect(hideDiskUsage({ type: 'custom' })).toBe(true)
    expect(hideDiskUsage({ type: 'wordpress' })).toBe(false)
    expect(hideDiskUsage({})).toBe(false)
  })
})

describe('disk usage', () => {
  const usage = { account_usage: 200 * MB, account_limit: 1024 * MB, wordpress_dir_usage: 500 * MB, uploads_dir_usage: 300 * MB, wordpress_db_usage: 50 * MB }

  it('formats usage and free space', () => {
    expect(wpDiskUsage(usage)).toBe('550 MB')
    expect(uploadsDirUsage(usage)).toBe('300 MB')
    expect(availableDiskSpace(usage, 'Unlimited')).toBe('824 MB')
  })

  it('shows no figure while the files are not measured yet, not the database alone (PA-1149 F8)', () => {
    expect(wpDiskUsage({ ...usage, wordpress_dir_usage: null, wordpress_db_usage: 753_664 })).toBe('—')
    expect(wpDiskUsage({ ...usage, wordpress_dir_usage: 0, wordpress_db_usage: 0 })).toBe('0 B')
  })

  it('shows the unlimited label without a limit and 0 B past the limit', () => {
    expect(availableDiskSpace({ ...usage, account_limit: null }, 'Unlimited')).toBe('Unlimited')
    expect(availableDiskSpace({ ...usage, account_usage: 2048 * MB }, 'Unlimited')).toBe('0 B')
  })
})

describe('isValidDomain', () => {
  it('accepts hostnames and rejects bare words', () => {
    expect(isValidDomain('staging.acme.com')).toBe(true)
    expect(isValidDomain('staging-blog.acme.co.uk')).toBe(true)
    expect(isValidDomain('staging.example.xn--p1ai')).toBe(true)
    expect(isValidDomain('acme')).toBe(false)
    expect(isValidDomain('acme.xn--')).toBe(false)
    expect(isValidDomain('')).toBe(false)
  })
})

describe('inPanelAlphaOnlineZone', () => {
  it('matches the zone and its subdomains', () => {
    expect(inPanelAlphaOnlineZone('panelalpha.online')).toBe(true)
    expect(inPanelAlphaOnlineZone(' Shop.PanelAlpha.Online. ')).toBe(true)
    expect(inPanelAlphaOnlineZone('staging.shop.panelalpha.online')).toBe(true)
    expect(inPanelAlphaOnlineZone('shop.panelalpha.direct')).toBe(false)
    expect(inPanelAlphaOnlineZone('notpanelalpha.online')).toBe(false)
    expect(inPanelAlphaOnlineZone(null)).toBe(false)
  })
})

describe('retryDomainParts', () => {
  const sameDomain = stagingDomainParts({ domain: 'acme.com', plan_settings: { domain_for_staging: { type: 'same_domain' } } })

  it('starts the subdomain field with the failed copy\'s own label', () => {
    expect(retryDomainParts(sameDomain, 'stg2.acme.com')).toEqual({ ...sameDomain, subdomain: 'stg2', domain: 'stg2.acme.com' })
  })

  it('keeps the default when the copy is not under the live domain or has no domain', () => {
    expect(retryDomainParts(sameDomain, 'stg2.other.com')).toBe(sameDomain)
    expect(retryDomainParts(sameDomain, 'a.b.acme.com')).toBe(sameDomain)
    expect(retryDomainParts(sameDomain, null)).toBe(sameDomain)
  })

  it('takes the whole domain on an any-domain plan', () => {
    const anyDomain = stagingDomainParts({ domain: 'acme.com', plan_settings: { domain_for_staging: { type: 'any_domain' } } })
    expect(retryDomainParts(anyDomain, 'copy.example.org').domain).toBe('copy.example.org')
  })

  it('leaves a copy whose name the Engine assigns alone', () => {
    const assigned = stagingDomainParts({ domain: 'shop.panelalpha.online', plan_settings: { domain_for_staging: { type: 'same_domain' } } })
    expect(retryDomainParts(assigned, 'abc.panelalpha.online')).toBe(assigned)
  })
})

import type { ServiceRow } from './services.types'
import { describe, expect, it } from 'vitest'
import { hasUsage, usageService } from './service-usage'

function row (overrides: Partial<ServiceRow> = {}): ServiceRow {
  return { id: 1, plan_name: 'Pro', status: 'active', plan_settings: { instance_limit: 5 }, instances: [], instances_count: 0, ...overrides }
}

describe('service-usage', () => {
  const account = { id: 11, domain: 'a.test' }

  it('has the Usage action where the panel offers it, for a plan with a hosting account that is not cancelled', () => {
    expect(hasUsage(row({ server_accounts: [account] }), true)).toBe(true)
    expect(hasUsage(row({ status: 'suspended', server_accounts: [account] }), true)).toBe(true)
    expect(hasUsage(row({ server_accounts: [account] }), false)).toBe(false)
    expect(hasUsage(row({ status: 'cancelled', server_accounts: [account] }), true)).toBe(false)
    expect(hasUsage(row({ server_accounts: [] }), true)).toBe(false)
    expect(hasUsage(row(), true)).toBe(false)
  })

  it('gives the card the row with its accounts, privileges and servers', () => {
    const service = usageService(row({ server_accounts: [account], privileges: ['hosting.manage_email'], email_server_enabled: true }))
    expect(service).toMatchObject({ id: 1, server_accounts: [account], privileges: ['hosting.manage_email'], email_server_enabled: true })
    expect(usageService(row()).server_accounts).toEqual([])
  })
})

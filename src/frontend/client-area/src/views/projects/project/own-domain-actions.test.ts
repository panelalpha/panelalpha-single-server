import { describe, expect, it, vi } from 'vitest'
import { effectScope } from 'vue'
import { onChangeDomainRequested } from '@/entities/project/change-domain-request'
import { ownDomainActions } from './own-domain-actions'

function instance (overrides: Record<string, unknown> = {}) {
  return {
    id: 7,
    hasManageDomainsPrivilege: () => true,
    hasChangeDomainPrivilege: () => true,
    ...overrides,
  }
}

describe('ownDomainActions', () => {
  it('opens the project\'s Domains page and asks the top bar for Change Domain', async () => {
    const push = vi.fn()
    const actions = ownDomainActions(instance(), { offeredSections: ['domains'], base: () => 'instances', push })

    actions.addDomain!()
    expect(push).toHaveBeenCalledWith('/instances/7/advanced/domains')

    const scope = effectScope()
    const open = vi.fn()
    scope.run(() => onChangeDomainRequested(() => 7, open))
    actions.changeDomain!()
    await Promise.resolve()
    expect(open).toHaveBeenCalledTimes(1)
    scope.stop()
  })

  it('leaves out a way the project does not allow', () => {
    const push = vi.fn()
    expect(ownDomainActions(instance(), { offeredSections: [], base: () => 'projects', push }).addDomain).toBeUndefined()
    expect(ownDomainActions(instance({ hasManageDomainsPrivilege: () => false }), { offeredSections: ['domains'], base: () => 'projects', push }).addDomain).toBeUndefined()
    expect(ownDomainActions(instance({ hasChangeDomainPrivilege: () => false }), { offeredSections: ['domains'], base: () => 'projects', push }).changeDomain).toBeUndefined()
    expect(ownDomainActions({ id: 7 }, { offeredSections: ['domains'], base: () => 'projects', push })).toEqual({})
  })
})

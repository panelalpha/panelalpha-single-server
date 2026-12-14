import type { InstanceResource } from '@/entities/project/instance-resource'
import { requestChangeDomain } from '@/entities/project/change-domain-request'

/** The SSL dialog's ways to a domain of the customer's own; one is left out when the project does not allow it. */
export interface OwnDomainActions {
  addDomain?: () => void
  changeDomain?: () => void
}

type OwnDomainSource = Pick<InstanceResource, 'id'> & Partial<Pick<InstanceResource, 'hasManageDomainsPrivilege' | 'hasChangeDomainPrivilege'>>

/** A privilege check the project carries and grants; a partial project (a test stub, an older payload) grants nothing. */
function grants (instance: OwnDomainSource, check: 'hasManageDomainsPrivilege' | 'hasChangeDomainPrivilege'): boolean {
  const method = instance[check]
  return typeof method === 'function' && method.call(instance) === true
}

/**
 * Add Domain opens the project's Domains page (`/{base}/{id}/advanced/domains`, `base` read on the click) when the panel offers
 * that page and the project allows it (the `domains` rule of `advanced-hosting-sections`); Change Domain opens the top bar's
 * dialog when the customer may change the domain.
 */
export function ownDomainActions (
  instance: OwnDomainSource,
  options: { offeredSections: readonly string[], base: () => string, push: (path: string) => unknown },
): OwnDomainActions {
  const actions: OwnDomainActions = {}
  if (options.offeredSections.includes('domains') && grants(instance, 'hasManageDomainsPrivilege')) {
    actions.addDomain = () => {
      void options.push(`/${options.base()}/${instance.id}/advanced/domains`)
    }
  }
  if (grants(instance, 'hasChangeDomainPrivilege')) {
    actions.changeDomain = () => requestChangeDomain(instance.id)
  }
  return actions
}

import type { ServiceRow } from './services.types'
import type { UsageService } from '@/entities/hosting-account/hosting-account.types'

// The Usage action of a plan row on My Plans (paid editions): the plan usage card of the hosting account, as the My Server frame had it.
// `/services` is the list the frame reads, so the row already carries the accounts, privileges and servers the card needs.

/** A plan row has the Usage action where the panel offers it, while the plan is not cancelled and has a hosting account. */
export function hasUsage (service: Pick<ServiceRow, 'status' | 'server_accounts'>, enabled: boolean): boolean {
  return enabled && service.status !== 'cancelled' && (service.server_accounts?.length ?? 0) > 0
}

/** The row as the card's service. */
export function usageService (service: ServiceRow): UsageService {
  return { ...service, plan_settings: service.plan_settings, server_accounts: service.server_accounts ?? [] }
}

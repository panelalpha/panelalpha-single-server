import type { HostingMenuService, UsageAccount } from '@/entities/hosting-account/hosting-account.types'

export interface ServiceInstance {
  id: number
  domain: string
  domain_type?: string | null
  parent_id?: number | null
}

/** `GET /services` row, as the legacy screen reads it. */
export interface Service {
  id: number
  plan_name: string
  status: 'active' | 'suspended' | 'cancelled' | string
  is_trial?: boolean
  trial_expiry_at?: string | null
  plan_settings: HostingMenuService['plan_settings'] & { instance_limit: number | string }
  plan_upgrade_link?: string | null
  instances: ServiceInstance[]
  /** The hosting accounts of the plan: `/services` is the list the My Server frame reads, so a row carries its fields too. */
  server_accounts?: UsageAccount[]
  privileges?: HostingMenuService['privileges']
  dns_server_enabled?: boolean
  email_server_enabled?: boolean
}

/** The row the table works on: `loadServices` adds the number of top-level instances. */
export interface ServiceRow extends Service {
  instances_count: number
}

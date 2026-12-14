// The parts of a hosting service (`GET /services`, `HostingService` of the My Server frame) that the hosting account pieces read.
// Structural, so the frame's service and a My Plans row both fit.

/** A hosting account as the account selector lists it (`item-text="domain"`, `item-value="id"`). */
export interface HostingAccountItem {
  id: number | string
  domain: string
}

/** A hosting account of a service with its plan usage. */
export interface UsageAccount {
  id: number
  domain: string
  diagnostic_mode?: boolean
}

/** What the frame menu reads of a service: its privileges and servers. */
export interface HostingMenuService {
  privileges?: string[]
  dns_server_enabled?: boolean
  email_server_enabled?: boolean
  plan_settings: {
    dns_management_enabled?: boolean
    allow_user_enable_ssh_access?: boolean
    default_ssh_access_enabled?: boolean
  }
}

/** What the plan usage card reads of a service. */
export interface UsageService extends HostingMenuService {
  id: number
  plan_upgrade_link?: string | null
  server_accounts: UsageAccount[]
}

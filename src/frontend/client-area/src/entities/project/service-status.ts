/** The notice of a project whose service is not active: a cancelled service is not called suspended. */
export type InactiveServiceMessageKey = 'message.serviceSuspended' | 'message.serviceCancelled'

/** The notice for a project of a suspended or cancelled service (`service_status`). */
export function inactiveServiceMessageKey (serviceStatus: string | null | undefined): InactiveServiceMessageKey {
  return serviceStatus === 'cancelled' ? 'message.serviceCancelled' : 'message.serviceSuspended'
}

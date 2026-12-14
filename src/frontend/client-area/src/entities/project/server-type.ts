import type { InstanceResource } from './instance-resource'

/** Whether the project is on a PanelAlpha Engine, not on a control panel. A project without a known type counts as on one. */
export function isOnEngine (instance: Pick<InstanceResource, 'hostingServerType'>): boolean {
  return (instance.hostingServerType ?? 'panelalpha') === 'panelalpha'
}

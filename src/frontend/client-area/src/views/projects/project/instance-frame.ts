import type { InstanceResource } from '@/entities/project/instance-resource'
import type { InactiveServiceMessageKey } from '@/entities/project/service-status'
import { inactiveServiceMessageKey } from '@/entities/project/service-status'

/** The alert the frame shows before it leaves the page. */
export type FrameAlertKey = InactiveServiceMessageKey | 'message.instanceInDiagnosticMode'

export interface FrameRedirect {
  /** The list the frame leaves to: `preferredSpaBase()`, `/projects` in every edition. */
  path: '/projects' | '/instances'
  alertKey?: FrameAlertKey
}

/**
 * The checks after the GET, in their order: suspended or cancelled service → list with its alert (its projects
 * are suspended with it, so they are inactive too); inactive → list, except a staging copy that failed, whose page
 * shows why and its Try again; diagnostic mode → list with an alert.
 * Returns `null` when the page may render.
 */
export function resolveFrameRedirect (
  instance: Pick<InstanceResource, 'isActive' | 'service_status' | 'diagnostic_mode'> & Partial<Pick<InstanceResource, 'failed' | 'staging'>>,
  preferredBase: '/projects' | '/instances',
): FrameRedirect | null {
  if (instance.service_status === 'suspended' || instance.service_status === 'cancelled') {
    return { path: preferredBase, alertKey: inactiveServiceMessageKey(instance.service_status) }
  }
  if (!instance.isActive && !isFailedCopy(instance)) {
    return { path: preferredBase }
  }
  if (instance.diagnostic_mode) {
    return { path: preferredBase, alertKey: 'message.instanceInDiagnosticMode' }
  }
  return null
}

function isFailedCopy (instance: Partial<Pick<InstanceResource, 'failed' | 'staging'>>): boolean {
  return Boolean(instance.failed) && Boolean(instance.staging)
}

/**
 * Pushes of a failed GET of the frame: the list only. Legacy pushed the 404 page first and the list replaced it at once, so the
 * 404 page was never seen; the view shows an alert about the failure instead (base#411).
 */
export function frameNotFoundPushes (preferredBase: '/projects' | '/instances'): ['/projects' | '/instances'] {
  return [preferredBase]
}

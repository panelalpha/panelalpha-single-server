import { useAlertsStore } from '@/shared/alerts/alerts.store'

// A project restored onto another server is made from a backup kept in a remote backup storage: the files, the
// databases and one domain come with it, the rest of the project's settings do not.

/** What such a restore does not carry, as the API names it (`not_restored`). */
export const NOT_CARRIED_KEYS = ['extra_domains', 'certificates', 'cron_jobs', 'ftp_logins', 'php', 'site_password', 'access_rules'] as const

/** The copy key of one thing that is not carried. */
export function notCarriedLabelKey (key: string): string {
  return `heading.instance.otherServerRestore.items.${key}`
}

/** A backup as the server rule reads it: its own server and the other servers it can be restored on. */
export interface BackupPlacement {
  server_id?: number | null
  other_server_ids?: number[] | null
}

/** The server of a service; `null` or missing when the panel does not say (the single-server edition). */
export interface ServicePlacement {
  server_id?: number | null
}

function serverOf (placed: ServicePlacement | null | undefined): number | null {
  return typeof placed?.server_id === 'number' ? placed.server_id : null
}

/** True only when both servers are known and differ. */
export function onOtherServer (from: ServicePlacement | null | undefined, to: ServicePlacement | null | undefined): boolean {
  const a = serverOf(from)
  const b = serverOf(to)
  return a !== null && b !== null && a !== b
}

/**
 * Whether a service can take a backup: a service whose server is unknown takes any (the API decides), otherwise the backup's own
 * server or one of the other servers it can be restored on.
 */
export function backupFitsService (backup: BackupPlacement, service: ServicePlacement | null | undefined): boolean {
  const server = serverOf(service)
  if (server === null) {
    return true
  }
  return backup.server_id === server || (backup.other_server_ids ?? []).includes(server)
}

/** Whether a backup restored into a service goes onto another server than its own. */
export function backupGoesToOtherServer (backup: BackupPlacement | null | undefined, service: ServicePlacement | null | undefined): boolean {
  return !!backup && onOtherServer(backup, service) && backupFitsService(backup, service)
}

/** The service of a project, looked up in the services list (ids compared as strings: `7` and `"7"` match). */
export function serviceOfProject<T extends { id: number | string }> (services: readonly T[], serviceId: unknown): T | undefined {
  if (typeof serviceId !== 'number' && typeof serviceId !== 'string') {
    return undefined
  }
  return services.find(service => String(service.id) === String(serviceId))
}

/** The note of a notification body or of a response `meta`: a non-empty string, else null. */
export function restoreNoteOf (value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value : null
}

/**
 * Shows the API's note about a restore onto another server. It stays until closed (it is too long for the auto close), and is not
 * shown twice while the same one is still on screen.
 */
export function showRestoreNote (note: string): void {
  const alerts = useAlertsStore()
  if (alerts.activeAlerts.some(alert => alert.successMessage === note)) {
    return
  }
  alerts.addAlert({ success: true, successMessage: note, sticky: true })
}

import type { EchoNotification } from './echo-events'

/**
 * Projects this tab removed because the user cancelled their create (the onboarding's Cancel Deploy). The Engine still ends the
 * cancelled create deploy a few seconds later, and the panel then sends `installation_failed` for it: that would show a failure
 * alert and put the removed project's card back as "Deploy failed". Its notifications are dropped for a while instead.
 * The panel may also finish the removal later (the Engine was busy, `DELETE` answered 202): until then the project list still
 * has the project, and it is left out of the list for that while too.
 */
const REMEMBER_MS = 5 * 60 * 1000

const removed = new Map<string, number>()

/** The project was removed after a cancelled create: its late install notifications are not shown. */
export function markProjectRemoved (id: number | string, now: number = Date.now()): void {
  for (const [project, until] of removed) {
    if (until <= now) {
      removed.delete(project)
    }
  }
  removed.set(String(id), now + REMEMBER_MS)
}

/** The removal did not happen (the delete was refused): the project's notifications are shown again. */
export function forgetProjectRemoved (id: number | string): void {
  removed.delete(String(id))
}

/** Whether this tab removed the project a moment ago (a cancelled create). */
export function isProjectRemoved (id: number | string | null | undefined, now: number = Date.now()): boolean {
  const key = id ?? ''
  if (key === '') {
    return false
  }
  const until = removed.get(String(key))
  return until !== undefined && until > now
}

/** Whether this notification is the late end of a create this tab cancelled and removed. */
export function isNotificationOfRemovedProject (n: EchoNotification, now: number = Date.now()): boolean {
  const instance = n.instance as { id?: number | string } | null | undefined
  return isProjectRemoved(instance?.id, now)
}

/** Tests only. */
export function resetRemovedProjects (): void {
  removed.clear()
}

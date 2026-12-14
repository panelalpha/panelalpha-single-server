import type { EntityPayload } from '@/shared/events/app-events'
import { api } from '@/shared/api/client'

// The install progress ends on the Echo push (`installation_finished|failed`). A browser whose websocket never connects (a proxy
// or a firewall that drops the upgrade, Reverb down) or that missed the push would spin forever, although the project is
// finished on the server. This reads the project while the progress waits and ends it from `async_status.installation`.

/** The interval between two reads of the project. */
export const INSTALLATION_POLL_INTERVAL_MS = 15_000
/**
 * While the websocket is connected the push is expected and the project is not read, so a held push (an onboarding solution
 * applied after the install) is not overtaken. After this long without a result the project is read anyway.
 */
export const INSTALLATION_POLL_CONNECTED_GRACE_MS = 5 * 60_000
/** The poll gives up after this long; the progress keeps its Back To Dashboard button. */
export const INSTALLATION_POLL_MAX_MS = 60 * 60_000

export type InstallationOutcome = 'finished' | 'failed'

/** The final state of the installation the project reports, or null while it runs (or the payload carries none). */
export function installationOutcome (instance: EntityPayload | null | undefined): InstallationOutcome | null {
  if (!instance || typeof instance !== 'object') {
    return null
  }
  const asyncStatus = (instance as { async_status?: unknown }).async_status
  if (!asyncStatus || typeof asyncStatus !== 'object') {
    return null
  }
  const installation = (asyncStatus as { installation?: unknown }).installation
  return installation === 'finished' || installation === 'failed' ? installation : null
}

/** `GET /instances/{id}`: the raw project, the same body the push carries under `instance`. */
export async function readInstallationInstance (id: number | string): Promise<EntityPayload | null> {
  const { data } = await api.get<{ data: NonNullable<EntityPayload> }>(`/instances/${id}`)
  return data?.data ?? null
}

export interface InstallationPollDeps {
  /** Reads the project (a failed read counts as "still running"). */
  readInstance: (id: number | string) => Promise<EntityPayload | null>
  /** True while the Echo websocket is connected. */
  realtimeConnected: () => boolean
  /** The poll's target is still the open progress of this project, not completed (checked before and after every read). */
  stillWaiting: () => boolean
  /** The project reached a final state: the same handler as the push. */
  onOutcome: (failed: boolean, instance: NonNullable<EntityPayload>) => void
  now?: () => number
}

export interface InstallationPoll {
  stop: () => void
}

/** Reads the project every interval until it reports a final state, the progress stops waiting, or the poll runs out. */
export function startInstallationPoll (id: number | string, deps: InstallationPollDeps): InstallationPoll {
  const now = deps.now ?? (() => Date.now())
  const startedAt = now()
  let timer: ReturnType<typeof setTimeout> | undefined
  let stopped = false

  function stop (): void {
    stopped = true
    if (timer !== undefined) {
      clearTimeout(timer)
      timer = undefined
    }
  }

  function schedule (): void {
    if (stopped) {
      return
    }
    if (now() - startedAt >= INSTALLATION_POLL_MAX_MS) {
      stop()
      return
    }
    timer = setTimeout(() => {
      timer = undefined
      void tick()
    }, INSTALLATION_POLL_INTERVAL_MS)
  }

  async function tick (): Promise<void> {
    if (stopped || !deps.stillWaiting()) {
      stop()
      return
    }
    if (deps.realtimeConnected() && now() - startedAt < INSTALLATION_POLL_CONNECTED_GRACE_MS) {
      schedule()
      return
    }
    let instance: EntityPayload | null
    try {
      instance = await deps.readInstance(id)
    } catch {
      instance = null
    }
    if (stopped || !deps.stillWaiting()) {
      stop()
      return
    }
    const outcome = installationOutcome(instance)
    if (instance && outcome !== null) {
      stop()
      deps.onOutcome(outcome === 'failed', instance)
      return
    }
    schedule()
  }

  schedule()

  return { stop }
}

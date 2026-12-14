import type { HomeResponse } from '@/shared/session/session.api'
import type { HubStatus } from '@/entities/hub/hub.api'
import { capability } from '@/shared/session/capabilities'

/** What the Hub pill shows: the Hub state of this server. */
export type HubPillState = 'loading' | 'connected' | 'off' | 'error'

/** The pill is for a panel that pairs with the Hub in its Client Area (`hub_pairing`). */
export function hubPillOffered (home: HomeResponse | null | undefined): boolean {
  return capability(home, 'hub_pairing')
}

/**
 * The state of the pill. A failed last fetch is `error` only while no fetch ever answered. A failed refetch (network blip, 429) keeps
 * a known state: `/home` `app.hub_paired` first (Settings refreshes it on Connect and Disconnect), else the last fetched status.
 * `loading` while the first fetch runs with no data, or when neither the fetch nor `/home` says anything. Otherwise the fetched
 * `paired` wins over `/home`.
 */
export function hubPillState (input: {
  status: HubStatus | null
  homePaired: boolean | undefined
  fetching: boolean
  failed: boolean
}): HubPillState {
  if (input.failed) {
    if (input.status === null) {
      return 'error'
    }
    return (input.homePaired ?? input.status.paired) ? 'connected' : 'off'
  }
  const paired = input.status?.paired ?? input.homePaired
  if (paired === undefined || (input.fetching && input.status === null)) {
    return 'loading'
  }
  return paired ? 'connected' : 'off'
}

/** How far this server's clock is off, in the largest whole unit (at least one minute). */
export interface HubClockSkew {
  amount: number
  unit: 'days' | 'hours' | 'minutes'
  ahead: boolean
}

/**
 * The Hub refused this server for its clock (`clock_skew_seconds`): the pairing is kept, but nothing reaches the Hub until the time is
 * corrected, so the owner is told by how much and which way. Null while the Hub accepts the server.
 */
export function hubClockSkew (status: HubStatus | null): HubClockSkew | null {
  const seconds = status?.paired ? status.clock_skew_seconds : null
  if (typeof seconds !== 'number' || seconds === 0) {
    return null
  }
  const off = Math.abs(seconds)
  const ahead = seconds > 0
  if (off >= 86_400) {
    return { amount: Math.floor(off / 86_400), unit: 'days', ahead }
  }
  if (off >= 3600) {
    return { amount: Math.floor(off / 3600), unit: 'hours', ahead }
  }
  return { amount: Math.max(1, Math.round(off / 60)), unit: 'minutes', ahead }
}

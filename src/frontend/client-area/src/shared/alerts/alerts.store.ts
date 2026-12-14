import { defineStore } from 'pinia'
import { ref } from 'vue'

export interface AlertPayload {
  success?: boolean
  successMessage?: string
  errorMessage?: string
  html_text?: string
  /** Not in legacy: the alert stays until the user closes it (no auto close). For a notice that must not vanish from an empty screen. */
  sticky?: boolean
  /**
   * Not in legacy: the alert reports an event that just happened (a realtime notification), not the answer of a load.
   * An equal alert still on screen belongs to an earlier event, so it is replaced and the new one gets its full time.
   */
  event?: boolean
}

export interface AlertItem extends AlertPayload {
  id: number
}

/** An alert closes itself after this long unless the pointer is over it. */
export const ALERT_AUTO_CLOSE_MS = 5000

/** The sentence an alert shows: what makes two alerts the same one. */
function alertText (payload: AlertPayload): string {
  return payload.errorMessage ?? payload.successMessage ?? payload.html_text ?? ''
}

/**
 * Screens call `addAlert`; `AlertManager` renders the list.
 * The id is `Math.ceil(Math.random() * 1000)` as in legacy, so it is not unique (two alerts can collide).
 *
 * An alert already on screen is not stacked again: a page that loads five sections of a project whose server
 * does not answer gets one "The server did not answer in time", not five.
 * An `event` alert is the exception: a retried install that fails the same way a second later must still say why,
 * so it takes the place of the earlier one instead of being dropped.
 */
export const useAlertsStore = defineStore('alerts', () => {
  const activeAlerts = ref<AlertItem[]>([])

  function addAlert (payload: AlertPayload) {
    const text = alertText(payload)
    const same = (item: AlertItem) => text !== '' && item.success === payload.success && alertText(item) === text
    const earlier = activeAlerts.value.filter(item => same(item))
    if (earlier.length > 0 && payload.event !== true) {
      return
    }
    const kept = activeAlerts.value.filter(item => !same(item))
    activeAlerts.value = kept.concat({ ...payload, id: newId(earlier) })
  }

  /**
   * A replacing alert must not reuse the id of the one it replaces, or the list keeps the old toast and its running timer.
   * Other ids may still collide, as in legacy.
   */
  function newId (taken: AlertItem[]): number {
    let id = Math.ceil(Math.random() * 1000)
    while (taken.some(item => item.id === id)) {
      id = id % 1000 + 1
    }
    return id
  }

  function removeAlert (id: number) {
    activeAlerts.value = activeAlerts.value.filter(item => item.id !== id)
  }

  return { activeAlerts, addAlert, removeAlert }
})

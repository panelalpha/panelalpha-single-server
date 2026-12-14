import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAlertsStore } from './alerts.store'

beforeEach(() => {
  setActivePinia(createPinia())
})

describe('alerts store', () => {
  it('adds an alert with an id between 1 and 1000 and keeps the payload', () => {
    const store = useAlertsStore()
    store.addAlert({ success: true, successMessage: 'Saved' })

    expect(store.activeAlerts).toHaveLength(1)
    expect(store.activeAlerts[0]).toMatchObject({ success: true, successMessage: 'Saved' })
    expect(store.activeAlerts[0]!.id).toBeGreaterThanOrEqual(1)
    expect(store.activeAlerts[0]!.id).toBeLessThanOrEqual(1000)
  })

  it('keeps one alert on screen for the same message (five project sections, one server-down toast)', () => {
    const store = useAlertsStore()
    const message = 'The server did not answer in time. Please try again in a moment.'

    for (let i = 0; i < 5; i++) {
      store.addAlert({ success: false, errorMessage: message })
    }

    expect(store.activeAlerts).toHaveLength(1)

    // Once it closed, the same message is shown again (a new failure after the first one went away).
    store.removeAlert(store.activeAlerts[0]!.id)
    store.addAlert({ success: false, errorMessage: message })
    expect(store.activeAlerts).toHaveLength(1)

    // Another message, or the same text as a success, is its own alert.
    store.addAlert({ success: false, errorMessage: 'Something else failed.' })
    store.addAlert({ success: true, successMessage: message })
    expect(store.activeAlerts).toHaveLength(3)
  })

  it('appends in order and removes by id', () => {
    const random = vi.spyOn(Math, 'random')
    random.mockReturnValueOnce(0.0015).mockReturnValueOnce(0.0025)
    const store = useAlertsStore()
    store.addAlert({ success: false, errorMessage: 'a' })
    store.addAlert({ success: true, successMessage: 'b' })
    expect(store.activeAlerts.map(item => item.id)).toEqual([2, 3])

    store.removeAlert(2)
    expect(store.activeAlerts.map(item => item.id)).toEqual([3])

    store.removeAlert(99)
    expect(store.activeAlerts).toHaveLength(1)
    random.mockRestore()
  })

  it('removes every alert that shares the id (legacy ids are random and can collide)', () => {
    const random = vi.spyOn(Math, 'random').mockReturnValue(0.5)
    const store = useAlertsStore()
    store.addAlert({ success: true })
    store.addAlert({ success: false })
    store.removeAlert(500)
    expect(store.activeAlerts).toEqual([])
    random.mockRestore()
  })

  it('replaces an equal alert still on screen with an event alert, so a retry that fails the same way says why again (PA-586 bug 3)', () => {
    const random = vi.spyOn(Math, 'random').mockReturnValue(0.5)
    const store = useAlertsStore()
    const reason = 'Error during installation shop instance. Message: container shop is not running'
    store.addAlert({ success: true, successMessage: 'Saved' })
    store.addAlert({ success: false, html_text: reason, event: true })
    const first = store.activeAlerts[1]!.id

    // The retry fails a second later, while the first toast is still counting down.
    store.addAlert({ success: false, html_text: reason, event: true })

    expect(store.activeAlerts).toHaveLength(2)
    expect(store.activeAlerts[0]).toMatchObject({ successMessage: 'Saved' })
    expect(store.activeAlerts[1]).toMatchObject({ html_text: reason, event: true })
    // A new id, so the list mounts a new toast with a full close timer.
    expect(store.activeAlerts[1]!.id).not.toBe(first)
    random.mockRestore()
  })

  it('still drops a load alert equal to an event alert on screen', () => {
    const store = useAlertsStore()
    store.addAlert({ success: false, errorMessage: 'The server did not answer in time.', event: true })
    store.addAlert({ success: false, errorMessage: 'The server did not answer in time.' })
    expect(store.activeAlerts).toHaveLength(1)
  })
})

import type { HomeResponse } from '@/shared/session/session.api'

/**
 * The terms HTML the sign-up page shows: `registration_tos`, or the control panel text
 * with `?control-panel-upgrade`. Shared by the terms line and the modal.
 */
export function resolveRegistrationTerms (home: HomeResponse | null | undefined, query: Record<string, unknown>): string {
  const app = home?.app
  if (!app) {
    return ''
  }

  if (Object.prototype.hasOwnProperty.call(query, 'control-panel-upgrade')) {
    return app.from_control_panel_registration?.tos ?? ''
  }

  return app.registration_tos ?? ''
}

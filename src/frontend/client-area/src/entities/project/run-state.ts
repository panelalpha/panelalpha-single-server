/**
 * Whether a project runs as deployed. The project's `status` is its suspension state, which filters and sorts read; the
 * panel's `display_status` is `running_with_errors` for an active project whose app runs but did not come up cleanly (the
 * Engine finished its last deploy with warnings), and `status_warnings` are the Engine's sentences about it. A `failed`
 * project (its hosting account was refused, its install or staging copy failed) carries why in `status_warnings` too.
 */
export const RUNNING_WITH_ERRORS = 'running_with_errors'

export const FAILED = 'failed'

export interface RunStateLike {
  display_status?: unknown
  status_warnings?: unknown
}

export function runsWithErrors (app: RunStateLike | null | undefined): boolean {
  return app?.display_status === RUNNING_WITH_ERRORS
}

/** The project failed to be made: its create, install or staging copy failed (`display_status` is `failed`). */
export function hasFailed (app: RunStateLike | null | undefined): boolean {
  return app?.display_status === FAILED
}

/**
 * The Engine's warnings of a project that runs with errors, or why a failed project failed, trimmed and non-empty; none
 * for any other project.
 */
export function statusWarnings (app: RunStateLike | null | undefined): string[] {
  if (!(runsWithErrors(app) || hasFailed(app)) || !Array.isArray(app?.status_warnings)) {
    return []
  }
  return app.status_warnings
    .filter((warning): warning is string => typeof warning === 'string')
    .map(warning => warning.trim())
    .filter(warning => warning !== '')
}

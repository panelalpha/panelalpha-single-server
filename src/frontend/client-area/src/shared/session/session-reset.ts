// Sign-out hook for module-level caches of the signed-in user's data. `shared/` must not know the entities that keep such caches
// (shared -> nothing above), so an entity module registers its reset here and `clearSession()` runs them all.
// A module that was never loaded has no cache to forget, so a late registration loses nothing.

const handlers = new Set<() => void>()

// The signal of the signed-in session. `clearSession()` (sign-out, 401) aborts it and it stays aborted until the next sign-in, so a
// request a page sends on its own (the SSL status of its projects) is not sent after the session ended, and one in flight stops,
// instead of answering 401 on the login page.
let sessionController = new AbortController()

/** Registers `handler` to run on every sign-out and 401 (`clearSession`). Registering the same function twice keeps one entry. */
export function onSessionCleared (handler: () => void): void {
  handlers.add(handler)
}

/** Aborts the session signal, then runs every registered handler; called by `clearSession()` only. */
export function runSessionClearedHandlers (): void {
  sessionController.abort()
  for (const handler of handlers) {
    handler()
  }
}

/** Aborted once the session ends (sign-out, 401); a fresh one after the next sign-in. */
export function sessionSignal (): AbortSignal {
  return sessionController.signal
}

/** A sign-in (or a `/home` with a user): the requests of the new session may go out again. */
export function renewSessionSignal (): void {
  if (sessionController.signal.aborted) {
    sessionController = new AbortController()
  }
}

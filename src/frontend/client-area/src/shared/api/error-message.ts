/**
 * Selection order: network error, `errors` bag, `message`, `error`, the generic message.
 * Unlike legacy, a message of the `errors` bag has no `field: ` prefix: the message
 * names its field already ("The password field must contain at least one number."), so the prefix repeated it.
 * String messages go through `rebrandResourceCopy` (v1 says "project" in every edition).
 * Deliberate edge-case deviations from legacy: a non-array bag value is
 * pushed whole (legacy `for...of` splits a string into characters); a truthy non-object `errors`
 * falls through to `message`; `data: null` gives the generic message (legacy throws). The same sentence under two
 * fields is listed once.
 */

import type { AxiosError } from 'axios'
import i18next from 'i18next'
import { rebrandResourceCopy } from './resource-paths'

interface ErrorLike {
  response?: {
    data?: {
      errors?: unknown
      message?: unknown
      error?: unknown
      error_code?: unknown
    } | null
  }
}

const NETWORK_ERROR_MESSAGE = 'Something went wrong. Please try again.'

/** The text of `message.networkError`; the constant is its English default while the translations are not loaded. */
function networkErrorMessage (): string {
  const text: unknown = i18next.t('message.networkError', { defaultValue: NETWORK_ERROR_MESSAGE })
  return typeof text === 'string' && text ? text : NETWORK_ERROR_MESSAGE
}

/** Same rule as `axios.isAxiosError`: an object with `isAxiosError === true`. Lets views check for HTTP errors without importing axios. */
export function isApiError (error: unknown): error is AxiosError {
  return typeof error === 'object' && error !== null && (error as { isAxiosError?: unknown }).isAxiosError === true
}

export function getErrorMessages (error: unknown): string[] {
  const response = (error as ErrorLike | null | undefined)?.response
  if (!response) {
    return [networkErrorMessage()]
  }

  const data = response.data ?? {}
  const messages: string[] = []

  if (data.errors && typeof data.errors === 'object') {
    for (const list of Object.values(data.errors as Record<string, unknown>)) {
      const items = Array.isArray(list) ? list : [list]
      for (const item of items) {
        messages.push(`${item}`)
      }
    }
  } else if (data.message) {
    messages.push(String(data.message))
  } else if (data.error) {
    messages.push(String(data.error))
  }

  // A body without a message is a web server's own error page (413, 414, 502, 504), whose text means nothing to the user.
  if (messages.length === 0) {
    messages.push(networkErrorMessage())
  }

  // One sentence once: the Engine refuses an import's `url` and `login_url` with the same text, which the dialog
  // would show twice.
  return [...new Set(messages.map(message => rebrandResourceCopy(message)))]
}

export function getErrorMessage (error: unknown): string {
  return getErrorMessages(error).join(' ')
}

/** The `error_code` of the error body, e.g. `git_working_tree_dirty` from `GitException`. */
export function getErrorCode (error: unknown): string | undefined {
  const code = (error as ErrorLike | null | undefined)?.response?.data?.error_code
  return typeof code === 'string' ? code : undefined
}

/** The text key of the long-call message (`message.longCallMayStillRun`). */
export const LONG_CALL_MESSAGE_KEY = 'message.longCallMayStillRun'

/**
 * True when a slow tool call may still be running on the server: a request error with no response, a 503 or a 504. The panel stops waiting
 * after 50 s and the proxy after 60 s, but the Engine goes on, so such a failure does not mean the work did not happen. An error that is
 * not a request error (a bug in the page) never reached the server, so it is not one.
 */
export function isLongCallFailure (error: unknown): boolean {
  if (!isApiError(error)) {
    return false
  }
  const status = error.response?.status
  return !error.response || status === 503 || status === 504
}

/**
 * The error text of a slow tool call (search and replace, language, database dump or import, URL fetch). When the call may still be running
 * on the server (`isLongCallFailure`), the text says that and not "failed". Any other error reads as usual.
 */
export function getLongCallErrorMessage (error: unknown, t: (key: string) => string): string {
  if (isLongCallFailure(error)) {
    return t(LONG_CALL_MESSAGE_KEY)
  }
  return getErrorMessage(error)
}

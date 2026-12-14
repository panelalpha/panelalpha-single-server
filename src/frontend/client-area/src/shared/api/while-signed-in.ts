import { isCancel } from 'axios'
import { sessionSignal } from '@/shared/session/session-reset'

/**
 * A read a page sends on its own for the signed-in user (the SSL status of a project). Once the session ended (sign-out, 401) it is
 * not sent, and one still in flight is aborted; both give `ended` instead of a request that answers 401 after the logout.
 */
export async function whileSignedIn<T> (request: (signal: AbortSignal) => Promise<T>, ended: T): Promise<T> {
  const signal = sessionSignal()
  if (signal.aborted) {
    return ended
  }
  try {
    return await request(signal)
  } catch (error) {
    if (signal.aborted && isCancel(error)) {
      return ended
    }
    throw error
  }
}

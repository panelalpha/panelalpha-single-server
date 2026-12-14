import { isApiError } from '@/shared/api/error-message'
import { rebrandResourceCopy } from '@/shared/api/resource-paths'

// How the Cloudflare token card reads a refusal of the Engine (a 422 with a bag of messages per field).

function bagOf (error: unknown): Record<string, unknown> | null {
  if (!isApiError(error) || error.response?.status !== 422) {
    return null
  }
  const bag = (error.response.data as { errors?: unknown } | null | undefined)?.errors
  return bag && typeof bag === 'object' ? bag as Record<string, unknown> : null
}

function messagesOf (value: unknown): string[] {
  return (Array.isArray(value) ? value : [value]).map(message => rebrandResourceCopy(String(message)))
}

/** The messages a refused save (422) puts on the `value` field (a token Cloudflare did not accept); empty for any other failure. */
export function tokenFieldErrors (error: unknown): string[] {
  const bag = bagOf(error)
  return bag && 'value' in bag ? messagesOf(bag.value) : []
}

/** The Engine refuses to remove the token while the project has Cloudflare tunnels (422 on `key`): a second confirm may send `force`. */
export function isLiveTunnelsRefusal (error: unknown): boolean {
  const bag = bagOf(error)
  return bag !== null && 'key' in bag
}

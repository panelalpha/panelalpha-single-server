import type { Tunnel, TunnelCreateBody, TunnelProvider } from './tunnels.api'

// What the "Public address" dialog shows and sends. Pure functions; the dialog renders the result.

/** The lifetimes of a new address, in minutes (the Engine accepts 5 to 43200). */
export const TTL_OPTIONS: ReadonlyArray<{ value: number, key: string }> = [
  { value: 60, key: 'hour' },
  { value: 1440, key: 'day' },
  { value: 10_080, key: 'week' },
  { value: 43_200, key: 'month' },
]

export const DEFAULT_TTL_MINUTES = 1440

/** PanelAlpha Online works for every project; Cloudflare only for a container project (it needs the project's own token). */
export function providerOptions (isContainer: boolean): TunnelProvider[] {
  return isContainer ? ['panelalpha', 'cloudflare'] : ['panelalpha']
}

/** The address the Preview button opened: shown as "Used by Preview" and kept (the delete button is not offered). */
export function isPreviewTunnel (tunnel: Pick<Tunnel, 'purpose'>): boolean {
  return tunnel.purpose === 'preview'
}

export interface TunnelForm {
  provider: TunnelProvider
  hostname: string
  ttl_minutes: number
}

/** Cloudflare needs the name; the PanelAlpha provider picks a free one when the field is empty. */
export function createBody (form: TunnelForm): TunnelCreateBody {
  const hostname = form.hostname.trim()
  return {
    ...(hostname === '' ? {} : { hostname }),
    provider: form.provider,
    purpose: 'default',
    ttl_minutes: form.ttl_minutes,
  }
}

/** Cloudflare without a stored token fails on the Engine, so the dialog says so and keeps Add off. */
export function needsCloudflareToken (provider: TunnelProvider, tokenSet: boolean | null): boolean {
  return provider === 'cloudflare' && tokenSet === false
}

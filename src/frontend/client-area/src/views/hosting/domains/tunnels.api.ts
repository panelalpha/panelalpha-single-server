import { api } from '@/shared/api/client'

// The public addresses (tunnel hostnames) of one domain of a project: `/instances/{id}/domains/{domain}/tunnels[/{hostname}]`.
// The client rewrites `instances` to `projects`. Reads are open to anyone with access; writes need the preview privilege.

export type TunnelProvider = 'panelalpha' | 'cloudflare'

export interface Tunnel {
  id?: number
  hostname: string
  provider: string
  purpose: string
  domain?: string | null
  url?: string
  /** ISO time the Engine removes the tunnel; `null` for one that does not expire. */
  valid_until: string | null
}

export interface TunnelCreateBody {
  /** Empty for the PanelAlpha provider: the Engine picks a free name. */
  hostname?: string
  provider: TunnelProvider
  purpose: 'default'
  ttl_minutes: number
}

function tunnelsPath (instanceId: number | string, domain: string): string {
  return `/instances/${instanceId}/domains/${encodeURIComponent(domain)}/tunnels`
}

/** `GET .../tunnels`: the Engine answers `{ data: [...] }`; a bare list is read too. */
export async function listTunnels (instanceId: number | string, domain: string): Promise<Tunnel[]> {
  const { data } = await api.get<{ data?: Tunnel[] } | Tunnel[]>(tunnelsPath(instanceId, domain))
  const list = Array.isArray(data) ? data : data.data
  return Array.isArray(list) ? list : []
}

/** `POST .../tunnels`: a refusal rejects (409 `tunnel_hostname_unavailable`, 422/502/503 `cloudflare_*`). */
export async function createTunnel (instanceId: number | string, domain: string, body: TunnelCreateBody): Promise<void> {
  await api.post(tunnelsPath(instanceId, domain), body)
}

/** `DELETE .../tunnels/{hostname}`. */
export async function deleteTunnel (instanceId: number | string, domain: string, hostname: string): Promise<void> {
  await api.delete(`${tunnelsPath(instanceId, domain)}/${encodeURIComponent(hostname)}`)
}

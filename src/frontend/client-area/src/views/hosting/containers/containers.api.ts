import { api } from '@/shared/api/client'

// Calls of the Containers screen, same contract as legacy. App-lite only.

/** The server account a group belongs to. */
export interface ContainerAccount {
  id: number
  username: string
  domain: string | null
}

/** One published port of a container: `published_port` is the port on the project's host that a proxy rule's `upstream_port` names. */
export interface ContainerPort {
  target_port: number
  published_port: number
  protocol: string
  host_ip: string | null
}

/**
 * One container of a project, in the shape the Engine documents (its `Container` schema), passed through by the panel. Its published
 * ports are read only when the row carries them: the Engine's container list does not report them yet.
 */
export interface Container {
  /** The container name, e.g. `project-app-1`. */
  name: string
  /** The compose service: the key of the container actions and logs. */
  service: string
  /** Docker's state: `created`, `running`, `paused`, `restarting`, `removing`, `exited` or `dead`. */
  status: string
  /** The status as `docker ps` words it, e.g. `Up 5 hours (healthy)`. */
  status_text: string
  /** The healthcheck result of a running container (`starting`, `healthy`, `unhealthy`); `null` without a healthcheck. */
  health: string | null
  image: string
  /** ISO 8601, UTC. */
  created_at: string | null
  /** The exit code of an exited or dead container; 0 otherwise. */
  exit_code: number
  /** Absent when the Engine does not report ports, which is not the same as `[]` (no ports). */
  ports?: ContainerPort[]
}

/** One item of `GET /services/{id}/containers`: the containers of one server account (empty when the engine failed for it). */
export interface ContainerGroup {
  account: ContainerAccount
  containers: Container[]
}

/** One item of `GET /services/{id}/proxy-rules`. */
export interface ProxyRule {
  id: number
  transport: string
  upstream_port: number
  upstream_protocol: string | null
  listen_port: number
  server_name: string | null
  upstream_host: string
  enabled?: boolean
  /** The project the rule belongs to (its engine username). */
  username?: string
}

/** Legacy `data.data ?? data`; a body that is not an array reads as empty. */
function asList<T> (body: unknown): T[] {
  const list = (body as { data?: unknown } | null)?.data ?? body
  return Array.isArray(list) ? list as T[] : []
}

/** `GET /services/{id}/containers`; with `accountId` only of that project, as the panel asks the Engine once per project. */
export async function listContainerGroups (serviceId: number, accountId?: number): Promise<ContainerGroup[]> {
  const { data } = await api.get<unknown>(`/services/${serviceId}/containers${accountId === undefined ? '' : `?account=${accountId}`}`)
  return asList<ContainerGroup>(data)
}

/** Body of `POST /services/{id}/proxy-rules`. `server_name` is the domain of an HTTP rule; a TCP or UDP rule has none. */
export interface ProxyRulePayload {
  transport: string
  listen_ip: string | null
  listen_port: number
  server_name: string | null
  upstream_host: string
  upstream_port: number
  upstream_protocol: string | null
  enabled: boolean
}

/**
 * `GET /services/{id}/proxy-rules`. Asked by Containers only with the `hosting.manage_proxy_routing` privilege (the Public URLs
 * dialog); the second consumer is Domains (the "Points to" column), which asks without that privilege, only for a panelalpha service or
 * single-server (app-lite).
 */
export async function listProxyRules (serviceId: number): Promise<ProxyRule[]> {
  const { data } = await api.get<unknown>(`/services/${serviceId}/proxy-rules`)
  return asList<ProxyRule>(data)
}

/** `POST /services/{id}/containers/{accountId}/action`: the whole project (`up`, `restart`, `stop`, `pull`, `down`). */
export async function projectAction (serviceId: number, accountId: number, action: string): Promise<void> {
  await api.post(`/services/${serviceId}/containers/${accountId}/action`, { action })
}

/** `POST /services/{id}/containers/{accountId}/{service}/action`: one container (`start`, `stop`, `restart`). The compose service name is encoded. */
export async function serviceAction (serviceId: number, accountId: number, service: string, action: string): Promise<void> {
  await api.post(`/services/${serviceId}/containers/${accountId}/${encodeURIComponent(service)}/action`, { action })
}

/** `GET /services/{id}/containers/{accountId}/{service}/logs?lines=200`. Legacy `data.data ?? data ?? ''`. */
export async function containerLogs (serviceId: number, accountId: number, service: string): Promise<string> {
  const { data } = await api.get<{ data?: string | null } | string | null>(`/services/${serviceId}/containers/${accountId}/${encodeURIComponent(service)}/logs?lines=200`)
  if (typeof data === 'string') {
    return data
  }
  return data?.data ?? ''
}

/** `POST /services/{id}/proxy-rules`. */
export async function createProxyRule (serviceId: number, body: ProxyRulePayload): Promise<void> {
  await api.post(`/services/${serviceId}/proxy-rules`, body)
}

/** Body of `PUT /services/{id}/proxy-rules/{ruleId}`: only the target and the on/off state change. `upstream_host` is the project's own username. */
export interface ProxyRuleUpdatePayload {
  upstream_host: string
  upstream_port: number
  upstream_protocol: string | null
  enabled: boolean
}

/** `PUT /services/{id}/proxy-rules/{ruleId}`. */
export async function updateProxyRule (serviceId: number, ruleId: number, body: ProxyRuleUpdatePayload): Promise<void> {
  await api.put(`/services/${serviceId}/proxy-rules/${ruleId}`, body)
}

/** `DELETE /services/{id}/proxy-rules/{ruleId}`. */
export async function deleteProxyRule (serviceId: number, ruleId: number): Promise<void> {
  await api.delete(`/services/${serviceId}/proxy-rules/${ruleId}`)
}

/** One item of `GET /server-accounts/{id}/domains`. Legacy keeps only the items with a `domain`. */
export interface AccountDomain {
  domain: string | null
}

/** `GET /server-accounts/{id}/domains`. */
export async function listDomains (accountId: number): Promise<AccountDomain[]> {
  const { data } = await api.get<unknown>(`/server-accounts/${accountId}/domains`)
  return asList<AccountDomain>(data)
}

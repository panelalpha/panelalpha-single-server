import type { Container, ProxyRule, ProxyRulePayload, ProxyRuleUpdatePayload } from './containers.api'
import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
import type { ContainerMetric } from '@/entities/project/project-metrics.api'
import { escapeHtml } from '@/shared/format/escape-html'
import { formatBytes } from '@/shared/format/format-bytes'

// Pure logic of the Containers screen, ported from the legacy view: `stateColor`/`canStart`/`canStop`, the uptime, the table headers and
// the project's Public URLs (its proxy rules). A container is read in the shape the Engine documents (`containers.api.ts`); until the
// Engine's container list reports ports there is no Ports column, and a public URL names the container port by hand.
// The hard-coded English copy of the view lives in `CONTAINERS_COPY` (no new i18n keys).

/** Host shown in an address when neither the rule nor the service has a name or an address (legacy `[server-ip]`). */
const SERVER_IP_FALLBACK = '[server-ip]'

/** Dash of the legacy copy: the uptime of a container that does not run, and the preview of an address that is not complete. */
const DASH = '—'

/** Shown for a CPU or memory value that is not known (no sample yet, or the metrics call failed). A plain hyphen, not the dash above. */
export const METRIC_FALLBACK = '-'

/** Lowest and highest port of a proxy rule (the backend's `min:1|max:65535`). */
export const PORT_MIN = 1
export const PORT_MAX = 65_535

/** Chip colour of a container state. */
export function stateColor (state: string): StatusLabelStatus {
  if (!state) {
    return 'gray'
  }
  const value = state.toLowerCase()
  if (value === 'running') {
    return 'success'
  }
  if (value === 'restarting') {
    return 'warning'
  }
  if (value === 'exited' || value === 'dead') {
    return 'error'
  }
  return 'gray'
}

/** An empty state can be started; running and restarting cannot. */
export function canStart (state: string): boolean {
  if (!state) {
    return true
  }
  const value = state.toLowerCase()
  return value !== 'running' && value !== 'restarting'
}

/** Only running and restarting containers can be stopped. */
export function canStop (state: string): boolean {
  if (!state) {
    return false
  }
  const value = state.toLowerCase()
  return value === 'running' || value === 'restarting'
}

/** Key of a service in the per-service loading map. */
export function serviceKey (accountId: number, service: string): string {
  return `${accountId}:${service}`
}

/** Hard-coded English copy of the view (kept as it is, no i18n keys). */
export const CONTAINERS_COPY = {
  /** Title of the column that shows how long a container runs (the `status_text` read by `containerUptime`). */
  uptimeColumn: 'Uptime',
  /** Titles of the columns that show the latest CPU and memory of a container (a project page only). */
  cpuColumn: 'CPU',
  memoryColumn: 'Memory',
  /** The project action that opens the Public URLs dialog (its proxy rules), and the title of the dialog. */
  publicUrls: 'Public URLs',
  noPublicUrls: 'No public URLs configured for this project',
  /** The Public URLs column of the container table and the per-container dialog. */
  publicUrlsColumn: 'Public URLs',
  noPublishedPorts: 'This container publishes no ports',
  portsWithoutUrl: (ports: readonly number[]): string => `${ports.length === 1 ? 'Port' : 'Ports'} ${ports.join(', ')}, no public URL`,
  urlCount: (count: number): string => count === 1 ? '1 URL' : `${count} URLs`,
  containerDialogTitle: (service: string): string => `Public URLs: ${service}`,
  noContainerPublicUrls: 'This container has no public URLs yet',
  portsUnknown: 'Ports unknown',
  portsUnknownHint: 'This Engine does not report the container ports. Use Public URLs above the table.',
  addPublicUrl: 'Add a public URL',
  cancelEdit: 'Cancel edit',
  copyAddress: 'Copy address',
  containerIntro: 'Send traffic from an address on the internet to a port of this container.',
  projectIntro: 'Send traffic from an address on the internet to a port of a container in this project.',
  addUrl: 'Add URL',
  saveUrl: 'Save',
  editPublicUrl: 'Edit public URL',
  editUrlAria: 'Edit',
  publicUrlUpdated: 'Public URL updated',
  enabledLabel: 'Enabled',
  upstreamProtocolLabel: 'Container protocol',
  /** Shown in edit mode: the domain, the path and the listen port of a rule cannot change. */
  editReadOnlyHint: 'The domain and the listen port cannot be changed. Remove the URL and add it again to change them.',
  containerPortLabel: 'Container port',
  /** The container ports the dialog offers as quick picks (those the container list reports). */
  publishedPortsLabel: 'Published ports',
  transportLabel: 'Protocol',
  domainLabel: 'Domain',
  listenPortLabel: 'Listen port',
  portRange: `Enter a port from ${PORT_MIN} to ${PORT_MAX}`,
  noDomain: 'Add a domain to this project before creating an HTTP public URL.',
  selectDomain: 'Select a domain for the public URL',
  publicUrlAdded: 'Public URL added',
  publicUrlRemoved: 'Public URL removed',
  arrow: '→',
  /** Subtitle of a rule in the dialog: `HTTPS · container port 3000 → port 443`. The first word follows the link (`isHttpsRule`). */
  ruleSubtitle: (rule: Pick<ProxyRule, 'transport' | 'upstream_port' | 'listen_port' | 'upstream_protocol'>): string => {
    const word = rule.transport === 'http' ? (isHttpsRule(rule) ? 'HTTPS' : 'HTTP') : transportTitle(rule.transport)
    return `${word} · container port ${rule.upstream_port} → port ${rule.listen_port}`
  },
}

/** The transports a public URL can use: HTTP with a domain, or a TCP or UDP stream on a listen port of the server. */
export const PUBLIC_URL_TRANSPORTS = [
  { value: 'http', title: 'HTTP' },
  { value: 'tcp', title: 'TCP' },
  { value: 'udp', title: 'UDP' },
] as const

export type PublicUrlTransport = typeof PUBLIC_URL_TRANSPORTS[number]['value']

function transportTitle (transport: string): string {
  return PUBLIC_URL_TRANSPORTS.find(item => item.value === transport)?.title ?? transport.toUpperCase()
}

/** A port typed in the dialog: a whole number from 1 to 65535, or `null`. */
export function parsePort (value: string | number | null | undefined): number | null {
  const text = String(value ?? '').trim()
  if (!/^\d+$/.test(text)) {
    return null
  }
  const port = Number(text)
  return port >= PORT_MIN && port <= PORT_MAX ? port : null
}

/** An HTTP rule is served over https on listen port 443 or when the container speaks https. */
export function isHttpsRule (rule: Pick<ProxyRule, 'listen_port' | 'upstream_protocol'>): boolean {
  return rule.listen_port === 443 || rule.upstream_protocol === 'https'
}

/** Public URL of an HTTP rule: https on port 443 or for an https upstream, the port left out on 80 and 443. */
export function buildUrlFromRule (rule: Pick<ProxyRule, 'listen_port' | 'upstream_protocol' | 'server_name'>, serverIp: string | null): string {
  const isHttps = isHttpsRule(rule)
  const scheme = isHttps ? 'https' : 'http'
  const host = rule.server_name || serverIp || SERVER_IP_FALLBACK
  const defaultPort = isHttps ? 443 : 80
  const portSuffix = rule.listen_port === defaultPort ? '' : `:${rule.listen_port}`
  return `${scheme}://${host}${portSuffix}/`
}

/** Where a rule answers: the URL of an HTTP rule, `server-ip:listen-port` of a TCP or UDP one. */
export function ruleAddress (rule: Pick<ProxyRule, 'transport' | 'listen_port' | 'upstream_protocol' | 'server_name'>, serverIp: string | null): string {
  return rule.transport === 'http' ? buildUrlFromRule(rule, serverIp) : `${serverIp || SERVER_IP_FALLBACK}:${rule.listen_port}`
}

/**
 * Preview of the address the dialog is about to add. An HTTP URL is https only on 443 (unlike `buildUrlFromRule`) and needs a domain;
 * a stream address needs only the listen port. An incomplete form shows the dash.
 */
export function previewPublicUrl (transport: string, domain: string | null, listenPort: number | null, serverIp: string | null = null): string {
  if (!listenPort) {
    return DASH
  }
  if (transport !== 'http') {
    return `${serverIp || SERVER_IP_FALLBACK}:${listenPort}`
  }
  if (!domain) {
    return DASH
  }
  const isHttps = listenPort === 443
  const defaultPort = isHttps ? 443 : 80
  const portSuffix = listenPort === defaultPort ? '' : `:${listenPort}`
  return `${isHttps ? 'https' : 'http'}://${domain}${portSuffix}/`
}

/** The rules of one project: a rule names its project in `username`, else by its upstream (the project's own app). */
export function projectRules (rules: readonly ProxyRule[], username: string | undefined): ProxyRule[] {
  return username === undefined ? [] : rules.filter(rule => (rule.username ?? rule.upstream_host) === username)
}

/**
 * The container ports of a project the dialog offers as quick picks: the published port of every container that reports its ports, once
 * each, in order. Empty until the Engine's container list reports ports.
 */
export function publishedPorts (containers: readonly Pick<Container, 'ports'>[]): number[] {
  const ports: number[] = []
  for (const container of containers) {
    for (const port of containerPublishedPorts(container) ?? []) {
      if (!ports.includes(port)) {
        ports.push(port)
      }
    }
  }
  return ports
}

/**
 * The published ports of one container (>= 1, once each, in order). `null` when the container carries no `ports` (the Engine does not
 * report them), which is not the same as an empty list (it publishes none).
 */
export function containerPublishedPorts (container: Pick<Container, 'ports'>): number[] | null {
  if (!container.ports) {
    return null
  }
  const ports: number[] = []
  for (const port of container.ports) {
    if (parsePort(port.published_port) !== null && !ports.includes(port.published_port)) {
      ports.push(port.published_port)
    }
  }
  return ports
}

/** The rules of the project that forward to a published port of this container. */
export function containerRules (rules: readonly ProxyRule[], username: string | undefined, container: Pick<Container, 'ports'>): ProxyRule[] {
  const ports = containerPublishedPorts(container) ?? []
  return projectRules(rules, username).filter(rule => ports.includes(rule.upstream_port))
}

/**
 * The rules of the project that match no container: their `upstream_port` is no container's published port. Empty when any container's
 * ports are unknown (a rule may belong to it); the shared Public URLs button is shown then anyway.
 */
export function unmatchedRules (rules: readonly ProxyRule[], username: string | undefined, containers: readonly Pick<Container, 'ports'>[]): ProxyRule[] {
  const known: number[] = []
  for (const container of containers) {
    const ports = containerPublishedPorts(container)
    if (ports === null) {
      return []
    }
    known.push(...ports)
  }
  return projectRules(rules, username).filter(rule => !known.includes(rule.upstream_port))
}

/**
 * What the Public URLs column shows for one container. `unknown`: its ports are absent. `none`: ports are reported but it publishes no
 * port >= 1. `ports`: it publishes ports and no rule forwards to them. `urls`: it has rules; `urls` are their distinct addresses (http
 * and https of one domain are two), the enabled rules first, then listen port 443, then the list order.
 */
export type PublicUrlsCell
  = | { kind: 'unknown' }
    | { kind: 'none' }
    | { kind: 'ports', ports: number[] }
    | { kind: 'urls', urls: string[] }

export function publicUrlsCell (rules: readonly ProxyRule[], username: string | undefined, container: Pick<Container, 'ports'>, serverIp: string | null): PublicUrlsCell {
  const ports = containerPublishedPorts(container)
  if (ports === null) {
    return { kind: 'unknown' }
  }
  if (ports.length === 0) {
    return { kind: 'none' }
  }
  const own = containerRules(rules, username, container)
  if (own.length === 0) {
    return { kind: 'ports', ports }
  }
  const rank = (rule: ProxyRule): number => (rule.enabled === false ? 2 : 0) + (rule.listen_port === 443 ? 0 : 1)
  // Host names are not case sensitive: `A.com` and `a.com` are one address.
  const urls = new Map<string, string>()
  for (const rule of [0, 1, 2, 3].flatMap(place => own.filter(item => rank(item) === place))) {
    const address = ruleAddress(rule, serverIp)
    const key = `${rule.transport}:${address.toLowerCase()}`
    if (!urls.has(key)) {
      urls.set(key, address)
    }
  }
  return { kind: 'urls', urls: [...urls.values()] }
}

/** The Add form of the Public URLs dialog. */
export interface PublicUrlForm {
  containerPort: string
  transport: PublicUrlTransport
  listenPort: string
  domain: string | null
  /** The on/off state of the rule; a new rule starts on. */
  enabled: boolean
  /** The protocol the project's app speaks (HTTP rules only); `http` when not set. */
  upstreamProtocol?: 'http' | 'https'
}

/** What is wrong with the form, per field (`null` when it can be sent). */
export function publicUrlErrors (form: PublicUrlForm): { containerPort: string | null, listenPort: string | null, domain: string | null } {
  return {
    containerPort: parsePort(form.containerPort) === null ? CONTAINERS_COPY.portRange : null,
    listenPort: parsePort(form.listenPort) === null ? CONTAINERS_COPY.portRange : null,
    domain: form.transport === 'http' && !form.domain ? CONTAINERS_COPY.selectDomain : null,
  }
}

/**
 * The rule the form creates for the project `username`: it forwards the listen port (and, for HTTP, the domain) to the typed container
 * port of the project's own app. `null` while the form has an error.
 */
export function publicUrlPayload (form: PublicUrlForm, username: string): ProxyRulePayload | null {
  const upstreamPort = parsePort(form.containerPort)
  const listenPort = parsePort(form.listenPort)
  const errors = publicUrlErrors(form)
  if (upstreamPort === null || listenPort === null || errors.domain !== null) {
    return null
  }
  const http = form.transport === 'http'
  return {
    transport: form.transport,
    listen_ip: null,
    listen_port: listenPort,
    server_name: http ? form.domain : null,
    upstream_host: username,
    upstream_port: upstreamPort,
    upstream_protocol: http ? (form.upstreamProtocol ?? 'http') : null,
    enabled: form.enabled,
  }
}

/** The Add form filled with the values of an existing rule, for the edit mode of the dialog. */
export function publicUrlFormFromRule (rule: ProxyRule): PublicUrlForm {
  return {
    containerPort: String(rule.upstream_port),
    transport: rule.transport === 'tcp' || rule.transport === 'udp' ? rule.transport : 'http',
    listenPort: String(rule.listen_port),
    domain: rule.server_name,
    enabled: rule.enabled !== false,
    upstreamProtocol: rule.upstream_protocol === 'https' ? 'https' : 'http',
  }
}

/**
 * The update of a rule: the container port, the protocol of an HTTP rule and the on/off state. The domain and the listen port are not
 * part of it. `upstream_host` is always the project's own username. `null` while the container port has an error.
 */
export function publicUrlUpdatePayload (form: PublicUrlForm, username: string): ProxyRuleUpdatePayload | null {
  const upstreamPort = parsePort(form.containerPort)
  if (upstreamPort === null) {
    return null
  }
  return {
    upstream_host: username,
    upstream_port: upstreamPort,
    upstream_protocol: form.transport === 'http' ? (form.upstreamProtocol ?? 'http') : null,
    enabled: form.enabled,
  }
}

/**
 * How long a container runs, from its `status_text` as `docker ps` words it (`Up 59 seconds`, `Up 2 hours (healthy)`,
 * `Up About an hour`): the text after `Up` without the health note. A container that does not run (`Exited (0) 2 hours ago`,
 * `Created`, `Restarting (1) …`) has no uptime: the dash.
 */
export function containerUptime (status: string): string {
  const text = (status ?? '').trim()
  if (!/^up\s/i.test(text)) {
    return DASH
  }
  const uptime = text.slice(3).trim().replace(/\s*\([^)]*\)$/, '')
  return uptime || DASH
}

export interface ContainerHeader {
  title: string
  key: string
  sortable: boolean
  align?: 'end'
}

/**
 * Headers of the container table, keyed by the container fields: Service and Image sort, the rest do not. `withMetrics` adds the CPU and
 * Memory columns before Actions (a project page, where the metrics of the project are asked); `withPublicUrls` adds Public URLs after Uptime.
 */
export function containerHeaders (t: (key: string) => string, withMetrics = false, withPublicUrls = false): ContainerHeader[] {
  return [
    { title: t('heading.hosting.containers.col.service'), key: 'service', sortable: true },
    { title: t('heading.hosting.containers.col.image'), key: 'image', sortable: true },
    { title: t('heading.hosting.containers.col.state'), key: 'status', sortable: false },
    { title: CONTAINERS_COPY.uptimeColumn, key: 'status_text', sortable: false },
    ...(withPublicUrls ? [{ title: CONTAINERS_COPY.publicUrlsColumn, key: 'public_urls', sortable: false }] : []),
    ...(withMetrics
      ? [
          { title: CONTAINERS_COPY.cpuColumn, key: 'cpu', sortable: false },
          { title: CONTAINERS_COPY.memoryColumn, key: 'memory', sortable: false },
        ]
      : []),
    { title: t('heading.hosting.containers.col.actions'), key: 'actions', sortable: false, align: 'end' },
  ]
}

/** The latest sample of a container: the metrics list is matched by container name. `undefined` when the list has no such container. */
export function metricOf (metrics: readonly ContainerMetric[], container: Pick<Container, 'name'>): ContainerMetric | undefined {
  return metrics.find(metric => metric.name === container.name)
}

/** CPU of a container as a percent of one core (`12.5%`); the hyphen without a sample. */
export function formatCpu (metric: Pick<ContainerMetric, 'cpu_percent'> | undefined): string {
  const value = metric?.cpu_percent
  return typeof value === 'number' && Number.isFinite(value) ? `${Number.parseFloat(value.toFixed(1))}%` : METRIC_FALLBACK
}

/** Memory of a container: used of the limit (`120 MB of 1 GB`), only the used part when there is no limit; the hyphen without a sample. */
export function formatMemory (metric: Pick<ContainerMetric, 'memory_bytes' | 'memory_limit_bytes'> | undefined): string {
  const used = metric?.memory_bytes
  if (typeof used !== 'number' || !Number.isFinite(used)) {
    return METRIC_FALLBACK
  }
  const limit = metric?.memory_limit_bytes
  return typeof limit === 'number' && limit > 0 ? `${formatBytes(used, 1)} of ${formatBytes(limit, 1)}` : formatBytes(used, 1)
}

/** One item of the project Actions menu; `color` is the hover colour of the item. */
export interface ProjectAction {
  id: 'up' | 'restart' | 'stop' | 'pull'
  title: string
  icon: string
  iconSize: string
  color?: string
}

/** Items of the project Actions menu in the legacy order, without the legacy `down`. */
export function projectActions (t: (key: string) => string): ProjectAction[] {
  return [
    { id: 'up', title: t('heading.hosting.containers.action.up'), icon: '$play', iconSize: '20' },
    { id: 'restart', title: t('heading.hosting.containers.action.restart'), icon: '$restore', iconSize: '20' },
    { id: 'stop', title: t('heading.hosting.containers.action.stop'), icon: '$pauseLine', iconSize: '20' },
    { id: 'pull', title: t('heading.hosting.containers.action.pull'), icon: '$downloadLine', iconSize: '20' },
  ]
}

/**
 * An action that stops or recreates containers, or removes a public URL: it runs only after the danger dialog.
 * `url` is the address the rule serves, `service` the project's app it forwards to.
 */
export type ConfirmedAction
  = | { scope: 'project', action: 'restart' | 'stop' | 'pull' }
    | { scope: 'service', action: 'restart' | 'stop', service: string }
    | { scope: 'url', rule: ProxyRule, url: string, service: string }

const CONFIRMED_PROJECT_ACTIONS = ['restart', 'stop', 'pull'] as const
const CONFIRMED_SERVICE_ACTIONS = ['restart', 'stop'] as const

function isOneOf<T extends string> (list: readonly T[], value: string): value is T {
  return (list as readonly string[]).includes(value)
}

/** The confirmed action of a project action, or `null` for one that runs at once (`up`). */
export function confirmedProjectAction (action: string): ConfirmedAction | null {
  return isOneOf(CONFIRMED_PROJECT_ACTIONS, action) ? { scope: 'project', action } : null
}

/** The confirmed action of a container action, or `null` for one that runs at once (`start`). */
export function confirmedServiceAction (service: string, action: string): ConfirmedAction | null {
  return isOneOf(CONFIRMED_SERVICE_ACTIONS, action) ? { scope: 'service', action, service } : null
}

export interface ConfirmCopy {
  /** HTML (`BasicModal` renders it with `v-safe-html`): the service name in it is escaped. */
  title: string
  message: string
  button: string
}

/** Title, message and button of the danger dialog. */
export function confirmCopy (target: ConfirmedAction | null, t: (key: string, options?: Record<string, unknown>) => string): ConfirmCopy {
  if (!target) {
    return { title: '', message: '', button: '' }
  }
  if (target.scope === 'url') {
    return {
      title: t('heading.hosting.containers.confirm.removeUrl.title'),
      message: t('heading.hosting.containers.confirm.removeUrl.message', {
        url: `<b>${escapeHtml(target.url)}</b>`,
        port: target.rule.upstream_port,
        service: `<b>${escapeHtml(target.service)}</b>`,
      }),
      button: t('button.remove'),
    }
  }
  if (target.scope === 'project') {
    return {
      title: t(`heading.hosting.containers.confirm.${target.action}.title`),
      message: t(`heading.hosting.containers.confirm.${target.action}.message`),
      button: t(`heading.hosting.containers.action.${target.action}`),
    }
  }
  const key = target.action === 'stop' ? 'serviceStop' : 'serviceRestart'
  const service = escapeHtml(target.service)
  return {
    title: t(`heading.hosting.containers.confirm.${key}.title`, { service }),
    message: t(`heading.hosting.containers.confirm.${key}.message`, { service: `<b>${service}</b>` }),
    button: t(`heading.hosting.containers.service.${target.action}`),
  }
}

/**
 * No group means not acting; without an action, any action of the group in progress counts.
 * `loading` is keyed by account id, as in `ContainersView`.
 */
export function isGroupActing (loading: Record<number, string | undefined>, accountId: number | null, action?: string): boolean {
  if (accountId === null) {
    return false
  }
  const current = loading[accountId]
  return action === undefined ? !!current : current === action
}

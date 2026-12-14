import type { ProxyRule } from './containers.api'
import { describe, expect, it } from 'vitest'
import {
  buildUrlFromRule,
  canStart,
  canStop,
  confirmCopy,
  confirmedProjectAction,
  confirmedServiceAction,
  containerHeaders,
  containerPublishedPorts,
  containerRules,
  CONTAINERS_COPY,
  containerUptime,
  formatCpu,
  formatMemory,
  isGroupActing,
  isHttpsRule,
  METRIC_FALLBACK,
  metricOf,
  parsePort,
  previewPublicUrl,
  projectActions,
  projectRules,
  publicUrlErrors,
  publicUrlFormFromRule,
  publicUrlPayload,
  publicUrlsCell,
  publicUrlUpdatePayload,
  publishedPorts,
  ruleAddress,
  serviceKey,
  stateColor,
  unmatchedRules,
} from './containers'

function rule (overrides: Partial<ProxyRule> = {}): ProxyRule {
  return {
    id: 1,
    transport: 'http',
    upstream_port: 8080,
    upstream_protocol: 'http',
    listen_port: 80,
    server_name: 'example.com',
    upstream_host: 'example',
    ...overrides,
  }
}

describe('container state', () => {
  it.each([
    ['running', 'success'],
    ['restarting', 'warning'],
    ['exited', 'error'],
    ['dead', 'error'],
    ['created', 'gray'],
    ['paused', 'gray'],
    ['RUNNING', 'success'],
  ])('colours %s as %s', (state, color) => {
    expect(stateColor(state)).toBe(color)
  })

  it('colours an empty state gray', () => {
    expect(stateColor('')).toBe('gray')
  })

  it.each([
    ['running', false, true],
    ['restarting', false, true],
    ['exited', true, false],
    ['dead', true, false],
    ['created', true, false],
    ['paused', true, false],
  ])('for %s: can start %s, can stop %s', (state, start, stop) => {
    expect(canStart(state)).toBe(start)
    expect(canStop(state)).toBe(stop)
  })

  it('an empty state can be started and not stopped', () => {
    expect(canStart('')).toBe(true)
    expect(canStop('')).toBe(false)
  })
})

describe('serviceKey', () => {
  it('joins the account and the service', () => {
    expect(serviceKey(11, 'web')).toBe('11:web')
  })
})

describe('containerUptime', () => {
  it('reads the time after `Up` of the status text without the health note', () => {
    expect(containerUptime('Up 59 seconds')).toBe('59 seconds')
    expect(containerUptime('Up 2 hours (healthy)')).toBe('2 hours')
    expect(containerUptime('Up About an hour')).toBe('About an hour')
  })

  it('gives the dash to a container that does not run', () => {
    expect(containerUptime('Exited (0) 2 hours ago')).toBe('—')
    expect(containerUptime('Restarting (1) 3 seconds ago')).toBe('—')
    expect(containerUptime('Created')).toBe('—')
    expect(containerUptime('')).toBe('—')
  })
})

describe('containerHeaders', () => {
  it('keys the columns by the documented container fields, with Service and Image sortable and no Ports column', () => {
    const headers = containerHeaders(key => key)
    expect(headers.map(header => [header.key, header.sortable])).toEqual([
      ['service', true],
      ['image', true],
      ['status', false],
      ['status_text', false],
      ['actions', false],
    ])
    expect(headers[0]?.title).toBe('heading.hosting.containers.col.service')
    expect(headers[3]?.title).toBe('Uptime')
    expect(headers[4]?.align).toBe('end')
  })
})

describe('containerHeaders with Public URLs and metrics', () => {
  it('puts Public URLs after Uptime and before CPU and Memory, not sortable', () => {
    expect(containerHeaders(key => key, false, true).map(header => header.key)).toEqual(['service', 'image', 'status', 'status_text', 'public_urls', 'actions'])
    expect(containerHeaders(key => key, true, true).map(header => header.key)).toEqual(['service', 'image', 'status', 'status_text', 'public_urls', 'cpu', 'memory', 'actions'])
    expect(containerHeaders(key => key, true).map(header => header.key)).toEqual(['service', 'image', 'status', 'status_text', 'cpu', 'memory', 'actions'])
    const column = containerHeaders(key => key, false, true)[4]
    expect(column?.title).toBe('Public URLs')
    expect(column?.sortable).toBe(false)
  })
})

describe('projectActions', () => {
  it('lists the legacy menu in order without Down (ID-46), with the line icons', () => {
    const items = projectActions(key => key)

    expect(items.map(item => item.id)).toEqual(['up', 'restart', 'stop', 'pull'])
    expect(items.map(item => item.icon)).toEqual(['$play', '$restore', '$pauseLine', '$downloadLine'])
    expect(items.every(item => item.iconSize === '20')).toBe(true)
    expect(items[0]?.title).toBe('heading.hosting.containers.action.up')
  })
})

describe('confirmed actions (ID-46)', () => {
  const t = (key: string, options?: Record<string, unknown>) => options ? `${key}:${JSON.stringify(options)}` : key

  it('asks before Restart, Stop All and Pull & Redeploy of the project, not before Start All', () => {
    expect(confirmedProjectAction('restart')).toEqual({ scope: 'project', action: 'restart' })
    expect(confirmedProjectAction('stop')).toEqual({ scope: 'project', action: 'stop' })
    expect(confirmedProjectAction('pull')).toEqual({ scope: 'project', action: 'pull' })
    expect(confirmedProjectAction('up')).toBeNull()
  })

  it('asks before Stop and Restart of one container, not before Start', () => {
    expect(confirmedServiceAction('web', 'stop')).toEqual({ scope: 'service', action: 'stop', service: 'web' })
    expect(confirmedServiceAction('web', 'restart')).toEqual({ scope: 'service', action: 'restart', service: 'web' })
    expect(confirmedServiceAction('web', 'start')).toBeNull()
  })

  it('takes the project texts and the action label as the button', () => {
    expect(confirmCopy({ scope: 'project', action: 'stop' }, t)).toEqual({
      title: 'heading.hosting.containers.confirm.stop.title',
      message: 'heading.hosting.containers.confirm.stop.message',
      button: 'heading.hosting.containers.action.stop',
    })
  })

  it('names the container, escaped, in the title and in bold in the message', () => {
    expect(confirmCopy({ scope: 'service', action: 'restart', service: '<i>web</i>' }, t)).toEqual({
      title: 'heading.hosting.containers.confirm.serviceRestart.title:{"service":"&lt;i&gt;web&lt;/i&gt;"}',
      message: 'heading.hosting.containers.confirm.serviceRestart.message:{"service":"<b>&lt;i&gt;web&lt;/i&gt;</b>"}',
      button: 'heading.hosting.containers.service.restart',
    })
  })

  it('names the URL, the port and the project, escaped, when a public URL is removed', () => {
    expect(confirmCopy({ scope: 'url', rule: rule({ id: 5, listen_port: 443, server_name: 'shop.example.com' }), url: 'https://shop.example.com/', service: '<web>' }, t)).toEqual({
      title: 'heading.hosting.containers.confirm.removeUrl.title',
      message: 'heading.hosting.containers.confirm.removeUrl.message:{"url":"<b>https://shop.example.com/</b>","port":8080,"service":"<b>&lt;web&gt;</b>"}',
      button: 'button.remove',
    })
  })

  it('has empty texts without a target', () => {
    expect(confirmCopy(null, t)).toEqual({ title: '', message: '', button: '' })
  })
})

describe('isGroupActing', () => {
  it('is false without a group, whatever is loading', () => {
    expect(isGroupActing({ 11: 'up' }, null)).toBe(false)
    expect(isGroupActing({ 11: 'up' }, null, 'up')).toBe(false)
  })

  it('reports any action of the group without an action argument, and only the named one with it', () => {
    expect(isGroupActing({ 11: 'pull' }, 11)).toBe(true)
    expect(isGroupActing({ 11: 'pull' }, 11, 'pull')).toBe(true)
    expect(isGroupActing({ 11: 'pull' }, 11, 'up')).toBe(false)
    expect(isGroupActing({ 11: undefined }, 11)).toBe(false)
    expect(isGroupActing({ 12: 'up' }, 11)).toBe(false)
  })
})

describe('parsePort', () => {
  it.each([
    ['1', 1],
    ['8080', 8080],
    [' 65535 ', 65_535],
    [443, 443],
  ])('reads %j as %j', (value, port) => {
    expect(parsePort(value)).toBe(port)
  })

  it.each(['', '0', '65536', '-1', '80.5', 'abc', '1e3', null, undefined])('refuses %j', value => {
    expect(parsePort(value)).toBeNull()
  })
})

describe('buildUrlFromRule and ruleAddress', () => {
  it('omits the port on 80 and uses the server name', () => {
    // eslint-disable-next-line unicorn/prefer-https -- plain http: a port 80 rule without an https upstream
    expect(buildUrlFromRule(rule(), '192.0.2.10')).toBe('http://example.com/')
  })

  it('uses https on 443 and for an https upstream, and keeps a non-default port', () => {
    expect(buildUrlFromRule(rule({ listen_port: 443 }), null)).toBe('https://example.com/')
    expect(buildUrlFromRule(rule({ listen_port: 8443, upstream_protocol: 'https' }), null)).toBe('https://example.com:8443/')
  })

  it('falls back to the server address and then to the placeholder', () => {
    expect(buildUrlFromRule(rule({ listen_port: 8000, server_name: null }), '192.0.2.10')).toBe('http://192.0.2.10:8000/')
    expect(buildUrlFromRule(rule({ listen_port: 8000, server_name: null }), null)).toBe('http://[server-ip]:8000/')
  })

  it('gives a stream rule the server address and its listen port', () => {
    expect(ruleAddress(rule({ transport: 'tcp', listen_port: 15_432, server_name: null }), '192.0.2.10')).toBe('192.0.2.10:15432')
    expect(ruleAddress(rule({ transport: 'udp', listen_port: 5353, server_name: null }), null)).toBe('[server-ip]:5353')
    expect(ruleAddress(rule(), null)).toBe(buildUrlFromRule(rule(), null))
  })

  it('words a rule as its transport, container port and listen port', () => {
    expect(CONTAINERS_COPY.ruleSubtitle(rule({ transport: 'tcp', upstream_port: 5432, listen_port: 15_432 }))).toBe('TCP · container port 5432 → port 15432')
    expect(CONTAINERS_COPY.ruleSubtitle(rule({ transport: 'http', upstream_port: 8080, listen_port: 80, upstream_protocol: 'http' }))).toBe('HTTP · container port 8080 → port 80')
    expect(CONTAINERS_COPY.ruleSubtitle(rule({ transport: 'http', upstream_port: 3000, listen_port: 443, upstream_protocol: 'http' }))).toBe('HTTPS · container port 3000 → port 443')
    expect(CONTAINERS_COPY.ruleSubtitle(rule({ transport: 'http', upstream_port: 3000, listen_port: 8443, upstream_protocol: 'https' }))).toBe('HTTPS · container port 3000 → port 8443')
  })

  it('tells an https rule by the listen port or the container protocol', () => {
    expect(isHttpsRule({ listen_port: 443, upstream_protocol: 'http' })).toBe(true)
    expect(isHttpsRule({ listen_port: 8443, upstream_protocol: 'https' })).toBe(true)
    expect(isHttpsRule({ listen_port: 80, upstream_protocol: 'http' })).toBe(false)
  })
})

describe('previewPublicUrl', () => {
  it('shows the dash without a listen port, and for HTTP without a domain', () => {
    expect(previewPublicUrl('http', 'example.com', null)).toBe('—')
    expect(previewPublicUrl('http', null, 8080)).toBe('—')
  })

  it('uses https only on 443 for HTTP', () => {
    expect(previewPublicUrl('http', 'example.com', 443)).toBe('https://example.com/')
    // eslint-disable-next-line unicorn/prefer-https -- plain http: a non-443 preview is never https
    expect(previewPublicUrl('http', 'example.com', 8443)).toBe('http://example.com:8443/')
  })

  it('shows the server address of a stream, without a domain', () => {
    expect(previewPublicUrl('tcp', null, 9091, '192.0.2.10')).toBe('192.0.2.10:9091')
    expect(previewPublicUrl('udp', null, 9091)).toBe('[server-ip]:9091')
  })
})

describe('projectRules', () => {
  it('keeps the rules of the project by their owner, else by their upstream', () => {
    const rules = [rule({ id: 1, username: 'alpha' }), rule({ id: 2, username: 'beta' }), rule({ id: 3, upstream_host: 'alpha' }), rule({ id: 4, upstream_host: 'beta' })]
    expect(projectRules(rules, 'alpha').map(item => item.id)).toEqual([1, 3])
    expect(projectRules(rules, undefined)).toEqual([])
  })
})

describe('publishedPorts', () => {
  it('is empty while the containers report no ports', () => {
    expect(publishedPorts([{}, { ports: [] }])).toEqual([])
  })

  it('lists each published port once, in order', () => {
    expect(publishedPorts([
      { ports: [{ target_port: 80, published_port: 8080, protocol: 'tcp', host_ip: null }, { target_port: 80, published_port: 8080, protocol: 'tcp', host_ip: '::' }] },
      { ports: [{ target_port: 5432, published_port: 5432, protocol: 'tcp', host_ip: '127.0.0.1' }, { target_port: 1, published_port: 0, protocol: 'tcp', host_ip: null }] },
    ])).toEqual([8080, 5432])
  })
})

describe('the Add form of the Public URLs dialog', () => {
  const http = { containerPort: '3000', transport: 'http' as const, listenPort: '80', domain: 'example.com', enabled: true }

  it('builds an HTTP rule with the domain to the typed container port of the project', () => {
    expect(publicUrlPayload(http, 'example')).toEqual({
      transport: 'http',
      listen_ip: null,
      listen_port: 80,
      server_name: 'example.com',
      upstream_host: 'example',
      upstream_port: 3000,
      upstream_protocol: 'http',
      enabled: true,
    })
  })

  it('builds a TCP or UDP rule without a domain or an upstream protocol', () => {
    expect(publicUrlPayload({ ...http, transport: 'udp', domain: null }, 'example')).toMatchObject({ transport: 'udp', server_name: null, upstream_protocol: null, listen_port: 80 })
    expect(publicUrlPayload({ ...http, transport: 'tcp' }, 'example')).toMatchObject({ transport: 'tcp', server_name: null })
  })

  it('names the field of each error and builds nothing while there is one', () => {
    expect(publicUrlErrors(http)).toEqual({ containerPort: null, listenPort: null, domain: null })
    expect(publicUrlErrors({ ...http, containerPort: '0', listenPort: '65536', domain: null })).toEqual({
      containerPort: 'Enter a port from 1 to 65535',
      listenPort: 'Enter a port from 1 to 65535',
      domain: 'Select a domain for the public URL',
    })
    expect(publicUrlErrors({ ...http, transport: 'tcp', domain: null }).domain).toBeNull()
    expect(publicUrlPayload({ ...http, containerPort: '' }, 'example')).toBeNull()
    expect(publicUrlPayload({ ...http, domain: null }, 'example')).toBeNull()
  })
})

describe('editing a public URL', () => {
  const form = { containerPort: '3000', transport: 'http' as const, listenPort: '80', domain: 'example.com', enabled: true }

  it('takes the on/off state of the form instead of always sending true', () => {
    expect(publicUrlPayload({ ...form, enabled: false }, 'example')).toMatchObject({ enabled: false })
    expect(publicUrlPayload({ ...form, upstreamProtocol: 'https' }, 'example')).toMatchObject({ upstream_protocol: 'https' })
  })

  it('fills the form from a rule', () => {
    const rule = { id: 3, transport: 'http', upstream_port: 8080, upstream_protocol: 'https', listen_port: 443, server_name: 'example.com', upstream_host: 'example', enabled: false }
    expect(publicUrlFormFromRule(rule)).toEqual({ containerPort: '8080', transport: 'http', listenPort: '443', domain: 'example.com', enabled: false, upstreamProtocol: 'https' })
    expect(publicUrlFormFromRule({ ...rule, transport: 'tcp', server_name: null, upstream_protocol: null, enabled: undefined })).toMatchObject({ transport: 'tcp', domain: null, enabled: true, upstreamProtocol: 'http' })
  })

  it('builds the update with the project username and no domain or listen port', () => {
    expect(publicUrlUpdatePayload(form, 'example')).toEqual({ upstream_host: 'example', upstream_port: 3000, upstream_protocol: 'http', enabled: true })
    expect(publicUrlUpdatePayload({ ...form, upstreamProtocol: 'https', enabled: false }, 'example')).toEqual({ upstream_host: 'example', upstream_port: 3000, upstream_protocol: 'https', enabled: false })
    expect(publicUrlUpdatePayload({ ...form, transport: 'udp' }, 'example')).toMatchObject({ upstream_protocol: null })
  })

  it('builds nothing while the container port has an error', () => {
    expect(publicUrlUpdatePayload({ ...form, containerPort: '70000' }, 'example')).toBeNull()
    expect(publicUrlUpdatePayload({ ...form, containerPort: '' }, 'example')).toBeNull()
  })
})

describe('container metrics', () => {
  const t = (key: string) => key

  it('adds the CPU and Memory columns before Actions only when asked', () => {
    expect(containerHeaders(t).map(column => column.key)).toEqual(['service', 'image', 'status', 'status_text', 'actions'])
    expect(containerHeaders(t, true).map(column => column.key)).toEqual(['service', 'image', 'status', 'status_text', 'cpu', 'memory', 'actions'])
    expect(containerHeaders(t, true).find(column => column.key === 'cpu')).toMatchObject({ title: CONTAINERS_COPY.cpuColumn, sortable: false })
  })

  it('matches a container to its sample by name', () => {
    const list = [{ name: 'a-web-1', service: 'web', cpu_percent: 1, memory_bytes: 2, memory_limit_bytes: 3 }]

    expect(metricOf(list, { name: 'a-web-1' })).toBe(list[0])
    expect(metricOf(list, { name: 'a-db-1' })).toBeUndefined()
  })

  it('shows CPU as a percent with one decimal at most, and the hyphen without a value', () => {
    expect(formatCpu({ cpu_percent: 12.5 })).toBe('12.5%')
    expect(formatCpu({ cpu_percent: 0 })).toBe('0%')
    expect(formatCpu({ cpu_percent: 7 })).toBe('7%')
    expect(formatCpu({ cpu_percent: null })).toBe(METRIC_FALLBACK)
    expect(formatCpu(undefined)).toBe('-')
  })

  it('shows memory as used of the limit, and the hyphen without a value', () => {
    const MB = 1024 * 1024
    expect(formatMemory({ memory_bytes: 256 * MB, memory_limit_bytes: 1024 * MB })).toBe('256 MB of 1 GB')
    expect(formatMemory({ memory_bytes: 256 * MB, memory_limit_bytes: null })).toBe('256 MB')
    expect(formatMemory({ memory_bytes: 256 * MB, memory_limit_bytes: 0 })).toBe('256 MB')
    expect(formatMemory({ memory_bytes: null, memory_limit_bytes: 1024 * MB })).toBe('-')
    expect(formatMemory(undefined)).toBe('-')
  })
})

function port (published: number, host: string | null = null) {
  return { target_port: 80, published_port: published, protocol: 'tcp', host_ip: host }
}

describe('containerPublishedPorts', () => {
  it('is null when the ports are absent and empty when there are none', () => {
    expect(containerPublishedPorts({})).toBeNull()
    expect(containerPublishedPorts({ ports: [] })).toEqual([])
  })

  it('skips port 0 and lists an IPv4 and IPv6 duplicate once', () => {
    expect(containerPublishedPorts({ ports: [port(0)] })).toEqual([])
    expect(containerPublishedPorts({ ports: [port(3003, '0.0.0.0'), port(3003, '::'), port(8080)] })).toEqual([3003, 8080])
  })
})

describe('publicUrlsCell', () => {
  const ip = '10.0.0.1'

  it('is unknown without ports and none without a published port', () => {
    expect(publicUrlsCell([], 'alpha', {}, ip)).toEqual({ kind: 'unknown' })
    expect(publicUrlsCell([], 'alpha', { ports: [] }, ip)).toEqual({ kind: 'none' })
    expect(publicUrlsCell([], 'alpha', { ports: [port(0)] }, ip)).toEqual({ kind: 'none' })
  })

  it('lists the ports of a container without rules', () => {
    expect(publicUrlsCell([rule({ username: 'alpha', upstream_port: 9999 })], 'alpha', { ports: [port(3003), port(8080)] }, ip)).toEqual({ kind: 'ports', ports: [3003, 8080] })
    expect(CONTAINERS_COPY.portsWithoutUrl([3003])).toBe('Port 3003, no public URL')
    expect(CONTAINERS_COPY.portsWithoutUrl([3003, 8080])).toBe('Ports 3003, 8080, no public URL')
  })

  it('lists every address once, http and https apart, the rules on 443 first', () => {
    const rules = [
      rule({ id: 1, username: 'alpha', listen_port: 80, server_name: 'a.example.com' }),
      rule({ id: 2, username: 'alpha', listen_port: 443, server_name: 'b.example.com' }),
      rule({ id: 3, username: 'alpha', listen_port: 443, server_name: 'a.example.com' }),
      rule({ id: 4, username: 'alpha', listen_port: 80, server_name: 'a.example.com' }),
    ]
    expect(publicUrlsCell(rules, 'alpha', { ports: [port(8080)] }, ip)).toEqual({ kind: 'urls', urls: ['https://b.example.com/', 'https://a.example.com/', ruleAddress(rules[0]!, ip)] })
    expect(CONTAINERS_COPY.urlCount(1)).toBe('1 URL')
    expect(CONTAINERS_COPY.urlCount(2)).toBe('2 URLs')
  })

  it('lists an enabled rule first and an address once whatever its case', () => {
    const rules = [
      rule({ id: 1, username: 'alpha', listen_port: 443, server_name: 'off.example.com', enabled: false }),
      rule({ id: 2, username: 'alpha', listen_port: 443, server_name: 'On.example.com' }),
      rule({ id: 3, username: 'alpha', listen_port: 443, server_name: 'on.example.com' }),
    ]
    expect(publicUrlsCell(rules, 'alpha', { ports: [port(8080)] }, ip)).toEqual({ kind: 'urls', urls: ['https://On.example.com/', 'https://off.example.com/'] })
    expect(publicUrlsCell([rules[0]!], 'alpha', { ports: [port(8080)] }, ip)).toEqual({ kind: 'urls', urls: ['https://off.example.com/'] })
  })

  it('lists a TCP rule as ip:port', () => {
    const rules = [rule({ username: 'alpha', transport: 'tcp', listen_port: 2222, server_name: null, upstream_protocol: null })]
    expect(publicUrlsCell(rules, 'alpha', { ports: [port(8080)] }, ip)).toEqual({ kind: 'urls', urls: ['10.0.0.1:2222'] })
  })
})

describe('containerRules and unmatchedRules', () => {
  const rules = [
    rule({ id: 1, username: 'alpha', upstream_port: 3003 }),
    rule({ id: 2, username: 'alpha', upstream_port: 8080 }),
    rule({ id: 3, username: 'alpha', upstream_port: 9999 }),
    rule({ id: 4, username: 'beta', upstream_port: 3003 }),
  ]
  const web = { ports: [port(3003)] }
  const api = { ports: [port(8080)] }

  it('keeps the project rules that forward to the container ports', () => {
    expect(containerRules(rules, 'alpha', web).map(item => item.id)).toEqual([1])
    expect(containerRules(rules, 'alpha', {})).toEqual([])
  })

  it('lists the project rules that match no container', () => {
    expect(unmatchedRules(rules, 'alpha', [web, api]).map(item => item.id)).toEqual([3])
  })

  it('is empty when a container has unknown ports', () => {
    expect(unmatchedRules(rules, 'alpha', [web, {}])).toEqual([])
  })
})

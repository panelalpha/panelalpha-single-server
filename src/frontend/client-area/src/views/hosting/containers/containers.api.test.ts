import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import {
  containerLogs,
  listContainerGroups,
  listProxyRules,
  projectAction,
  serviceAction,
  updateProxyRule,
} from './containers.api'

vi.mock('@/shared/api/client', () => ({
  api: {
    get: vi.fn(),
    post: vi.fn(),
    put: vi.fn(),
  },
}))

const container = {
  name: 'example-web-1',
  service: 'web',
  status: 'running',
  status_text: 'Up 5 hours (healthy)',
  health: 'healthy',
  image: 'nginx:1.27',
  created_at: '2026-11-24T07:31:56Z',
  exit_code: 0,
}
const group = { account: { id: 11, username: 'example', domain: 'example.com' }, containers: [container] }

describe('containers.api', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('lists the container groups of the service and returns data.data', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: [group] } })

    await expect(listContainerGroups(1)).resolves.toEqual([group])
    expect(api.get).toHaveBeenCalledWith('/services/1/containers')
  })

  it('asks only about one project when its account is given', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: [group] } })

    await expect(listContainerGroups(1, 11)).resolves.toEqual([group])
    expect(api.get).toHaveBeenCalledWith('/services/1/containers?account=11')
  })

  it('reads a body without the data envelope as the list', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: [group] })

    await expect(listContainerGroups(1)).resolves.toEqual([group])
  })

  it('turns a body that is not an array into an empty list', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { message: 'nope' } } })
    await expect(listContainerGroups(1)).resolves.toEqual([])

    vi.mocked(api.get).mockResolvedValue({ data: null })
    await expect(listProxyRules(1)).resolves.toEqual([])
  })

  it('lists the proxy rules of the service', async () => {
    const rules = [{ id: 4, transport: 'http', upstream_port: 8080, upstream_protocol: 'http', listen_port: 80, server_name: null }]
    vi.mocked(api.get).mockResolvedValue({ data: { data: rules } })

    await expect(listProxyRules(1)).resolves.toEqual(rules)
    expect(api.get).toHaveBeenCalledWith('/services/1/proxy-rules')
  })

  it('posts a project action with its action in the body', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { success: true } })

    await projectAction(1, 11, 'up')

    expect(api.post).toHaveBeenCalledWith('/services/1/containers/11/action', { action: 'up' })
  })

  it('posts a container action on the container of the account', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { success: true } })

    await serviceAction(1, 11, 'web', 'restart')

    expect(api.post).toHaveBeenCalledWith('/services/1/containers/11/web/action', { action: 'restart' })
  })

  it('encodes the service name in the path of a container action and of its logs', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { success: true } })
    vi.mocked(api.get).mockResolvedValue({ data: { data: '' } })

    await serviceAction(1, 11, 'web/../x y', 'stop')
    await containerLogs(1, 11, 'web/../x y')

    expect(api.post).toHaveBeenCalledWith('/services/1/containers/11/web%2F..%2Fx%20y/action', { action: 'stop' })
    expect(api.get).toHaveBeenCalledWith('/services/1/containers/11/web%2F..%2Fx%20y/logs?lines=200')
  })

  it('reads the logs with 200 lines and returns the text', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: 'line 1\nline 2' } })

    await expect(containerLogs(1, 11, 'web')).resolves.toBe('line 1\nline 2')
    expect(api.get).toHaveBeenCalledWith('/services/1/containers/11/web/logs?lines=200')
  })

  it('returns an empty string for logs without text', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: '' } })
    await expect(containerLogs(1, 11, 'web')).resolves.toBe('')

    vi.mocked(api.get).mockResolvedValue({ data: 'plain text' })
    await expect(containerLogs(1, 11, 'web')).resolves.toBe('plain text')
  })

  it('rejects when the request fails, so the caller can show the error', async () => {
    vi.mocked(api.get).mockRejectedValue(new Error('Server Error'))

    await expect(listContainerGroups(1)).rejects.toThrow('Server Error')
  })

  it('updates a proxy rule with PUT and the body as it is', async () => {
    const body = { upstream_host: 'example', upstream_port: 9090, upstream_protocol: 'https', enabled: false }
    vi.mocked(api.put).mockResolvedValue({ data: {} })

    await updateProxyRule(1, 5, body)

    expect(api.put).toHaveBeenCalledWith('/services/1/proxy-rules/5', body)
  })
})

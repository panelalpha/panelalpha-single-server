import { afterEach, describe, expect, it, vi } from 'vitest'
import { on, resetAppEvents } from '@/shared/events/app-events'
import {
  buildEchoOptions,
  createChannelAuthorizer,
  createEchoClient,
  PUSHER_KEY,
  readXsrfToken,
  resolveEchoConfig,
} from './echo-client'
import { AI_CONSOLE_EVENT_NAMES } from './echo-events'
import { markProjectRemoved, resetRemovedProjects } from './removed-projects'

vi.mock('laravel-echo', () => ({ default: vi.fn() }))
vi.mock('pusher-js', () => ({ default: class FakePusher {} }))

const FakePusherClass = class {} as never

const config = { authEndpoint: '/api/broadcasting/auth', host: 'api.test', port: 8443, path: '/ws' }
const home = { user: { gravatar_hash: 'abc' } }

type Handler = (payload: never) => void

function fakeEcho () {
  const handlers = new Map<string, Handler>()
  let notification: Handler = () => {}
  const privateChannel = vi.fn((_name: string) => channel)
  const channel = {
    notification: vi.fn((cb: Handler) => {
      notification = cb
      return channel
    }),
    listen: vi.fn((event: string, cb: Handler) => {
      handlers.set(event, cb)
      return channel
    }),
  }
  const disconnect = vi.fn()
  return {
    instance: { private: privateChannel, disconnect } as never,
    privateChannel,
    channel,
    disconnect,
    notify: (n: unknown) => notification(n as never),
    // pusher-js hands every channel listener the event's metadata as the second argument (`Dispatcher.emit`).
    deliver: (event: string, payload: unknown) => handlers.get(event)!(payload as never, {} as never),
  }
}

function setup () {
  const echoes: Array<ReturnType<typeof fakeEcho>> = []
  const createEcho = vi.fn((_options: unknown) => {
    const echo = fakeEcho()
    echoes.push(echo)
    return echo.instance
  })
  const addNotification = vi.fn()
  const showRestoreNote = vi.fn()
  const refreshHome = vi.fn()
  const base = createEchoClient({
    createEcho,
    refreshHome,
    getConfig: () => config,
    getXsrfToken: () => 'tok',
  })
  // The shell passes the handler per connect; every test below connects through it.
  const client = Object.create(base, {
    connect: { value: (home: Parameters<typeof base.connect>[0]) => base.connect(home, { addNotification, showRestoreNote }) },
  }) as typeof base
  return { client, echoes, createEcho, addNotification, showRestoreNote, refreshHome }
}

afterEach(() => {
  resetAppEvents()
  resetRemovedProjects()
})

describe('resolveEchoConfig', () => {
  const loc = { hostname: 'app.test', port: '', protocol: 'https:' }

  it('uses the legacy defaults', () => {
    expect(resolveEchoConfig({}, loc)).toEqual({
      authEndpoint: '/api/broadcasting/auth', host: 'app.test', port: 443, path: '/ws',
    })
    expect(resolveEchoConfig({}, { ...loc, protocol: 'http:' }).port).toBe(80)
    expect(resolveEchoConfig({}, { ...loc, port: '2140' }).port).toBe(2140)
  })

  it('prefers the env overrides', () => {
    expect(resolveEchoConfig({
      VITE_API_URL: 'https://api.test/api',
      VITE_WEBSOCKET_HOST: 'ws.test',
      VITE_WEBSOCKET_PORT: '6001',
      VITE_WEBSOCKET_PATH: '/sock',
    }, loc)).toEqual({ authEndpoint: 'https://api.test/api/broadcasting/auth', host: 'ws.test', port: 6001, path: '/sock' })
    expect(resolveEchoConfig({ VITE_WEBSOCKET_AUTH_ENDPOINT: '/custom' }, loc).authEndpoint).toBe('/custom')
  })
})

describe('options', () => {
  it('keeps the legacy connection options', () => {
    const options = buildEchoOptions(config, 'tok', FakePusherClass)
    expect(options).toMatchObject({
      broadcaster: 'pusher',
      key: PUSHER_KEY,
      cluster: '',
      wsHost: 'api.test',
      wsPort: 8443,
      wssPort: 8443,
      wsPath: '/ws',
      forceTLS: false,
      disableStats: true,
      enabledTransports: ['ws', 'wss'],
      withoutInterceptors: true,
    })
    expect(options.Pusher).toBe(FakePusherClass)
    expect(typeof options.channelAuthorization.customHandler).toBe('function')
  })

  it('reads XSRF-TOKEN from the cookie, decoded', () => {
    expect(readXsrfToken('a=1; XSRF-TOKEN=ab%3D%3D; b=2')).toBe('ab==')
    expect(readXsrfToken('a=1')).toBeUndefined()
  })

  it('authorizes with credentials and the XSRF header', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ status: 200, json: () => Promise.resolve({ auth: 'k:s' }) })
    vi.stubGlobal('fetch', fetchMock)
    const callback = vi.fn()

    createChannelAuthorizer('/api/broadcasting/auth', 'tok')({ socketId: '1.2', channelName: 'private-user.abc' }, callback)
    await vi.waitFor(() => expect(callback).toHaveBeenCalled())

    expect(fetchMock).toHaveBeenCalledWith('/api/broadcasting/auth', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-XSRF-TOKEN': 'tok' },
      credentials: 'include',
      body: 'socket_id=1.2&channel_name=private-user.abc',
    })
    expect(callback).toHaveBeenCalledWith(null, { auth: 'k:s' })
    vi.unstubAllGlobals()
  })

  it('reports a non-200 authorization as an error', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ status: 403, json: () => Promise.resolve({}) }))
    const callback = vi.fn()

    createChannelAuthorizer('/x', undefined)({ socketId: '1', channelName: 'c' }, callback)
    await vi.waitFor(() => expect(callback).toHaveBeenCalled())

    expect(callback.mock.calls[0][0]).toBeInstanceOf(Error)
    expect(callback.mock.calls[0][1]).toBeNull()
    vi.unstubAllGlobals()
  })
})

describe('echo client', () => {
  it('creates Echo with the options and subscribes the private user channel', async () => {
    const { client, createEcho, echoes } = setup()
    await client.connect(home)

    expect(createEcho).toHaveBeenCalledTimes(1)
    expect(createEcho.mock.calls[0][0]).toMatchObject({ key: PUSHER_KEY, wsHost: 'api.test', forceTLS: false })
    expect(echoes[0].privateChannel).toHaveBeenCalledWith('user.abc')
    expect(echoes[0].channel.notification).toHaveBeenCalledTimes(1)
    expect(echoes[0].channel.listen.mock.calls.map(c => c[0])).toEqual([
      'DiagnosticModeEnabled', 'SslCertificateInstalled', 'ImportStatusChanged', 'DeployLogUpdated',
      ...AI_CONSOLE_EVENT_NAMES.map(name => `.${name}`),
    ])
    expect(echoes[0].channel.listen.mock.calls.map(c => c[0])).toContain('.ai_console.turn_finished')
    expect(echoes[0].channel.listen.mock.calls.map(c => c[0])).toContain('.text_delta')
    expect(client.connected).toBe(true)
  })

  it('does not connect without a user', async () => {
    const { client, createEcho } = setup()
    await client.connect({ user: null })
    await client.connect(null)
    expect(createEcho).not.toHaveBeenCalled()
    expect(client.connected).toBe(false)
  })

  it('exposes the Pusher connection under Echo, and null without a client', async () => {
    const connection = { state: 'connected', bind: vi.fn(), unbind: vi.fn() }
    const client = createEchoClient({
      createEcho: () => ({ ...(fakeEcho().instance as object), connector: { pusher: { connection } } }) as never,
      getConfig: () => config,
      getXsrfToken: () => undefined,
      refreshHome: vi.fn(),
    })
    expect(client.connection).toBeNull()
    await client.connect(home)
    expect(client.connection).toBe(connection)
    client.disconnect()
    expect(client.connection).toBeNull()
  })

  it('hands over the note of an installation restored or copied onto another server, also when the bell is off', async () => {
    const { client, echoes, showRestoreNote } = setup()
    await client.connect(home)

    echoes[0].notify({ id: 'r1', type: 'user.instance.installation_finished', enabled: true, instance: { id: 1 } })
    expect(showRestoreNote).not.toHaveBeenCalled()

    echoes[0].notify({ id: 'r2', type: 'user.instance.installation_finished', enabled: false, instance: { id: 2 }, restore_note: 'Cron jobs were not restored.', not_restored: ['cron_jobs'] })
    expect(showRestoreNote).toHaveBeenCalledExactlyOnceWith('Cron jobs were not restored.')
  })

  it('adds a notification only when enabled, and always maps the type to the bus', async () => {
    const { client, echoes, addNotification } = setup()
    const seen = vi.fn()
    on('staging-install-finished', seen)
    await client.connect(home)

    echoes[0].notify({ id: 'n1', type: 'user.instance.create_staging_finished', enabled: false, instance: { id: 1 } })
    expect(addNotification).not.toHaveBeenCalled()
    expect(seen).toHaveBeenCalledWith({ id: 1 })

    const body = { id: 'n2', type: 'user.instance.create_staging_finished', enabled: true, instance: { id: 2 } }
    echoes[0].notify(body)
    expect(addNotification).toHaveBeenCalledTimes(1)
    expect(addNotification.mock.calls[0][0]).toMatchObject({ id: 'n2', type: body.type, data: body, read_at: null })
    expect(seen).toHaveBeenCalledTimes(2)
  })

  it.each([
    // A login from a new device has no bus rule, it only lands in the bell.
    [{ id: 'd1', type: 'user.system.new_device_login', enabled: true, html_text: 'New sign-in', device: { ip_address: '203.0.113.7' } }, 'backup-item-changed', []],
    [{ id: 'a1', type: 'user.instance.automatic_backup.create_finished', enabled: true, backup: { id: 11 } }, 'backup-item-changed', [[{ id: 11 }]]],
    [{ id: 'a2', type: 'user.instance.automatic_backup.create_failed', enabled: true, backup: { id: 12 } }, 'backup-item-changed', [[{ id: 12 }]]],
    [{ id: 'i1', type: 'user.instance.import_finished', enabled: true, instance: { id: 3 } }, 'instance-installation-finished', [[{ id: 3 }]]],
    [{ id: 'i2', type: 'user.instance.import_failed', enabled: true, instance: { id: 4 } }, 'instance-installation-failed', [[{ id: 4 }]]],
  ] as Array<[{ id: string, type: string, enabled: boolean }, string, unknown[][]]>)('puts %o pushed on the private user channel in the bell at once', async (body, event, calls) => {
    const { client, echoes, addNotification } = setup()
    const seen = vi.fn()
    on(event as never, seen)
    await client.connect(home)

    expect(echoes[0].privateChannel).toHaveBeenCalledWith('user.abc')
    echoes[0].notify(body)

    expect(addNotification).toHaveBeenCalledTimes(1)
    expect(addNotification.mock.calls[0][0]).toMatchObject({ id: body.id, type: body.type, data: body, read_at: null })
    expect(seen.mock.calls).toEqual(calls)
  })

  it('drops the late installation_failed of a create this tab cancelled and removed (PA-628 F3)', async () => {
    const { client, echoes, addNotification } = setup()
    const failed = vi.fn()
    const changed = vi.fn()
    on('instance-installation-failed', failed)
    on('instance-item-changed', changed)
    await client.connect(home)
    markProjectRemoved(15)

    echoes[0].notify({ id: 'f1', type: 'user.instance.installation_failed', enabled: true, html_text: 'Installation of shop failed.', instance: { id: 15 } })
    expect(addNotification).not.toHaveBeenCalled()
    expect(failed).not.toHaveBeenCalled()
    expect(changed).not.toHaveBeenCalled()

    // Another project's failure still lands.
    echoes[0].notify({ id: 'f2', type: 'user.instance.installation_failed', enabled: true, html_text: 'Installation of blog failed.', instance: { id: 16 } })
    expect(addNotification).toHaveBeenCalledTimes(1)
    expect(failed).toHaveBeenCalledWith({ id: 16 })
  })

  it('still reaches the bus and refreshes /home when connect gets no addNotification handler', async () => {
    const echo = fakeEcho()
    const refreshHome = vi.fn()
    const client = createEchoClient({
      createEcho: () => echo.instance,
      refreshHome,
      getConfig: () => config,
      getXsrfToken: () => 'tok',
    })
    const seen = vi.fn()
    on('staging-install-finished', seen)
    await client.connect(home)

    echo.notify({ id: 'n1', type: 'user.instance.create_staging_finished', enabled: true, instance: { id: 1 } })
    expect(seen).toHaveBeenCalledWith({ id: 1 })

    echo.notify({ type: 'user.instance.installation_finished', instance: {} })
    expect(refreshHome).toHaveBeenCalledTimes(1)
  })

  it('refreshes /home on installation_finished only', async () => {
    const { client, echoes, refreshHome } = setup()
    await client.connect(home)

    echoes[0].notify({ type: 'user.instance.installation_failed' })
    expect(refreshHome).not.toHaveBeenCalled()

    echoes[0].notify({ type: 'user.instance.installation_finished', instance: {} })
    expect(refreshHome).toHaveBeenCalledTimes(1)
  })

  it('routes the listen channels to the bus, with the metadata pusher-js appends', async () => {
    const { client, echoes } = setup()
    const diagnostic = vi.fn()
    const ssl = vi.fn()
    const imported = vi.fn()
    const deploy = vi.fn()
    const aiConsole = vi.fn()
    on('ai-console-event', aiConsole)
    on('diagnostic-mode-enabled', diagnostic)
    on('ssl-certificate-installed', ssl)
    on('import-status-changed', imported)
    on('deploy-log-updated', deploy)
    await client.connect(home)

    echoes[0].deliver('DiagnosticModeEnabled', { applications: [{ id: 1 }, { id: 2 }] })
    echoes[0].deliver('SslCertificateInstalled', { application: { id: 3 } })
    echoes[0].deliver('ImportStatusChanged', { application: { id: 4 } })
    echoes[0].deliver('DeployLogUpdated', { log: 'x' })
    echoes[0].deliver('.ai_console.turn_started', { type: 'turn_started', conversation_id: 'c1', invocation_id: 'i1' })
    echoes[0].deliver('.text_delta', { type: 'text_delta', invocation_id: 'i1', delta: 'Hi' })

    expect(aiConsole).toHaveBeenNthCalledWith(1, { name: 'ai_console.turn_started', event: { type: 'turn_started', conversation_id: 'c1', invocation_id: 'i1' } })
    expect(aiConsole).toHaveBeenNthCalledWith(2, { name: 'text_delta', event: { type: 'text_delta', invocation_id: 'i1', delta: 'Hi' } })
    expect(diagnostic).toHaveBeenCalledTimes(2)
    expect(ssl).toHaveBeenCalledWith({ id: 3 })
    expect(imported).toHaveBeenCalledWith({ id: 4 })
    expect(deploy).toHaveBeenCalledWith({ log: 'x' })
  })

  it('disconnects on sign-out', async () => {
    const { client, echoes } = setup()
    await client.connect(home)
    client.disconnect()

    expect(echoes[0].disconnect).toHaveBeenCalledTimes(1)
    expect(client.connected).toBe(false)
    client.disconnect()
    expect(echoes[0].disconnect).toHaveBeenCalledTimes(1)
  })

  it('loads the libraries on connect, and a disconnect while they load wins (audit A7)', async () => {
    let release: () => void = () => {}
    const loadLibraries = vi.fn(() => new Promise<never>(resolve => {
      release = () => resolve({ Echo: class {}, Pusher: class {} } as never)
    }))
    const createEcho = vi.fn(() => fakeEcho().instance)
    const client = createEchoClient({ createEcho, loadLibraries, getConfig: () => config, getXsrfToken: () => 'tok', refreshHome: vi.fn() })

    const pending = client.connect(home)
    expect(loadLibraries).toHaveBeenCalledTimes(1)
    client.disconnect()
    release()
    await pending

    expect(createEcho).not.toHaveBeenCalled()
    expect(client.connected).toBe(false)
  })

  it('rejects when the libraries fail to load', async () => {
    const client = createEchoClient({
      loadLibraries: () => Promise.reject(new Error('Failed to fetch dynamically imported module')),
      getConfig: () => config,
      getXsrfToken: () => 'tok',
      refreshHome: vi.fn(),
    })
    await expect(client.connect(home)).rejects.toThrow('dynamically imported')
    expect(client.connected).toBe(false)
  })

  it('reconnecting disconnects the old client first, so listeners do not stack', async () => {
    const { client, echoes, addNotification } = setup()
    await client.connect(home)
    await client.connect(home)

    expect(echoes[0].disconnect).toHaveBeenCalledTimes(1)
    expect(echoes[1].disconnect).not.toHaveBeenCalled()

    const seen = vi.fn()
    on('push-to-live-finished', seen)
    echoes[1].notify({ id: 'n', type: 'user.instance.push_to_live_finished', enabled: true, instance: {} })
    expect(seen).toHaveBeenCalledTimes(1)
    expect(addNotification).toHaveBeenCalledTimes(1)
  })
})

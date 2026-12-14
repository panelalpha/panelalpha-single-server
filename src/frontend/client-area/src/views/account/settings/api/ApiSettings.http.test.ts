import type { VueWrapper } from '@vue/test-utils'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { accessFixture, activityPage, mcpActivityFixture, mcpTokenFixture, restActivityFixture, tokenFixture } from '@/entities/api-access/api-access.fixtures'
import { api } from '@/shared/api/client'
import { openDialogs } from '@/shared/ui/modal/dialog-shell.fixtures'
import { mountKit } from '@/test/mount-kit'
import ApiSettings from './ApiSettings.vue'
import ApiDocsView from './docs/ApiDocsView.vue'

// Settings, API and its REST reference on the Community backend, with only the HTTP client mocked: the switches from
// `/community/api-access`, Connect AI's MCP tokens from `/mcp-tokens`, and REST from the user API, the owner's own keys of
// `/user-api/tokens`, their calls and the reference of `<panel>/api`.

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn(), defaults: { baseURL: 'https://panel.test/api' } },
  apiBaseUrl: () => 'https://panel.test/api',
}))

vi.mock('./docs/ApiDocsReference.vue', () => ({
  default: defineComponent({
    name: 'ApiDocsReference',
    props: { document: { type: Object, required: true }, dark: { type: Boolean, required: true } },
    setup: (_props, { slots }) => () => h('div', { 'data-testid': 'api-docs-reference' }, slots['sidebar-start']?.()),
  }),
}))

type Answer = unknown | ((params: Record<string, unknown>) => unknown)

/** Answers `<METHOD> <url>`, the body as `{ data }`; anything else fails the test. */
function serve (answers: Record<string, Answer>) {
  for (const method of ['get', 'post', 'put', 'delete'] as const) {
    vi.mocked(api[method]).mockImplementation(async (url: string, second?: unknown) => {
      const key = `${method.toUpperCase()} ${url}`
      if (!(key in answers)) {
        throw new Error(`unexpected ${key}`)
      }
      const answer = answers[key]
      const params = method === 'get' ? ((second as { params?: Record<string, unknown> } | undefined)?.params ?? {}) : {}
      return { data: typeof answer === 'function' ? (answer as (params: Record<string, unknown>) => unknown)(params) : answer }
    })
  }
}

/** Every request in the order it was sent, as `[METHOD, url, params-or-body]`. */
function calls (): unknown[][] {
  return (['get', 'post', 'put', 'delete'] as const)
    .flatMap(method => {
      const { calls: sent, invocationCallOrder } = vi.mocked(api[method]).mock
      return sent.map((call, index) => ({ order: invocationCallOrder[index]!, call: [method.toUpperCase(), ...call] }))
    })
    // eslint-disable-next-line unicorn/no-array-sort -- `toSorted` is not in the app tsconfig lib (es2022); `flatMap` made a copy
    .sort((a, b) => a.order - b.order)
    .map(({ call }) => call)
}

async function mountSettings (path = '/my-account?tab=api', innerWidth = 1500) {
  setActivePinia(createPinia())
  window.innerWidth = innerWidth
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/my-account', name: 'my-account', component: { render: () => null } },
      { path: '/my-account/api/docs', name: 'account-api-docs', component: { render: () => null } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = await mountKit(ApiSettings, { global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}

function el<T extends HTMLElement = HTMLElement> (testid: string, root: ParentNode = document): T | null {
  return root.querySelector<T>(`[data-testid="${CSS.escape(testid)}"]`)
}

function text (testid: string, root: ParentNode = document): string {
  return el(testid, root)?.textContent?.trim() ?? ''
}

async function click (testid: string, root: ParentNode = document) {
  el(testid, root)!.click()
  await flushPromises()
}

function inputOf (testid: string): HTMLInputElement {
  return document.querySelector<HTMLInputElement>(`[data-testid="${CSS.escape(testid)}"] input`)!
}

async function type (testid: string, value: string) {
  const input = inputOf(testid)
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}

async function check (testid: string, value: boolean) {
  const input = inputOf(testid)
  if (input.checked !== value) {
    input.click()
  }
  await flushPromises()
}

async function chooseExpiry (wrapper: VueWrapper, value: string) {
  const host = el('api-token-expiry')!
  wrapper.findAllComponents({ name: 'VSelect' }).find(item => host === item.element || host.contains(item.element))!.vm.$emit('update:modelValue', value)
  await flushPromises()
}

/** `id` is the row's key: the token's id, `<engine>:<id>` for a token the list names the Engine of. */
async function rowAction (kind: 'rest' | 'mcp', id: number | string, action: string) {
  await click('api-token-actions', el(`api-token-${id}`, el(`api-tokens-${kind}`)!)!)
  await click(action, el(`api-token-menu-${id}`)!)
}

async function confirm (action: 'revoke' | 'delete') {
  await check(`api-token-${action}-confirm`, true)
  await click('api-token-confirm-submit')
}

describe('Community Settings, API over HTTP (the default backend)', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    document.body.innerHTML = ''
  })

  it('reads the switches, the MCP tokens and their activity from the Community routes, MCP first', async () => {
    serve({
      'GET /community/api-access': accessFixture(),
      'GET /mcp-tokens': { data: [mcpTokenFixture()] },
      'GET /mcp-tokens/activity': activityPage([mcpActivityFixture()]),
    })
    const { wrapper } = await mountSettings()

    expect(calls()[0]).toEqual(['GET', '/community/api-access'])
    expect(calls()).toHaveLength(3)
    expect(calls()).toEqual(expect.arrayContaining([['GET', '/mcp-tokens'], ['GET', '/mcp-tokens/activity', { params: { page: 1 } }]]))
    expect(text('api-token-name', el('api-token-7')!)).toBe('Cursor')
    expect(text('api-token-server-url', el('api-tokens-mcp')!)).toBe('https://panel.test/mcp')
    wrapper.unmount()
  })

  it('creates, changes, revokes and deletes an MCP token through /mcp-tokens, leaving commands out for everything', async () => {
    let tokens = [mcpTokenFixture()]
    serve({
      'GET /community/api-access': accessFixture(),
      'GET /mcp-tokens': () => ({ data: tokens }),
      'GET /mcp-tokens/activity': activityPage([]),
      'GET /user-api/projects': { data: [{ username: 'shop', name: 'Shop', domain: 'shop.example.com' }] },
      'POST /mcp-tokens': { data: { ...mcpTokenFixture({ id: 8, name: 'Laptop' }), plain_text_token: 'mcp-secret' } },
      'PUT /mcp-tokens/7/commands': { data: mcpTokenFixture({ commands: ['project_list'] }) },
      'PUT /mcp-tokens/7/projects': { data: mcpTokenFixture({ commands: ['project_list'], projects: ['shop'] }) },
      'PUT /mcp-tokens/7/revoke': () => {
        tokens = [mcpTokenFixture({ revoked_at: '2026-11-25T10:00:00Z' })]
        return {}
      },
      'DELETE /mcp-tokens/7': {},
    })
    const { wrapper } = await mountSettings()

    await click('api-token-create', el('api-tokens-mcp')!)
    expect(text('api-token-access-all')).toBe('settings.api.mcp.everything')
    await type('api-token-name', 'Laptop')
    await chooseExpiry(wrapper, 'never')
    await click('api-token-submit')
    expect(calls().at(-1)).toEqual(['POST', '/mcp-tokens', { name: 'Laptop', expires_in: null }])
    await check('api-token-confirm', true)
    await click('api-token-continue')
    expect(openDialogs(wrapper)).toBe(0)

    await rowAction('mcp', 7, 'api-token-edit')
    await check('api-token-access-some', true)
    await check('api-token-permissions-group-read-check', true)
    await click('api-token-submit')
    expect(calls().at(-1)).toEqual(['PUT', '/mcp-tokens/7/commands', { commands: ['project_list'] }])

    await rowAction('mcp', 7, 'api-token-edit')
    await check('api-token-projects-some', true)
    await check('api-token-project-shop', true)
    await click('api-token-submit')
    expect(calls().at(-1)).toEqual(['PUT', '/mcp-tokens/7/projects', { projects: ['shop'] }])

    await rowAction('mcp', 7, 'api-token-revoke')
    await confirm('revoke')
    expect(calls().slice(-2)).toEqual([['PUT', '/mcp-tokens/7/revoke'], ['GET', '/mcp-tokens']])

    await rowAction('mcp', 7, 'api-token-delete')
    await confirm('delete')
    expect(calls().at(-1)).toEqual(['DELETE', '/mcp-tokens/7'])
    expect(el('api-token-7', el('api-tokens-mcp')!)).toBeNull()
    // The project choice is the user API's (read by each dialog), the MCP token itself is Connect AI's.
    expect(calls().filter(([, url]) => String(url).startsWith('/user-api'))).toEqual([['GET', '/user-api/projects'], ['GET', '/user-api/projects'], ['GET', '/user-api/projects']])
    wrapper.unmount()
  })

  // The table on a wide screen, the cards on a narrow one.
  it.each([1500, 500])('changes, revokes, deletes and filters the activity of the MCP token of one id on its own Engine (%ipx)', async innerWidth => {
    // Two Engines (Multi) number their tokens apart: token 7 of Engine 1 and token 7 of Engine 2 are two rows.
    const laptop = mcpTokenFixture({ engine_id: 1, name: 'Laptop' })
    const server = mcpTokenFixture({ engine_id: 2, name: 'Server' })
    let tokens = [laptop, server]
    serve({
      'GET /community/api-access': accessFixture(),
      'GET /mcp-tokens': () => ({ data: tokens }),
      'GET /mcp-tokens/activity': activityPage([]),
      'PUT /mcp-tokens/7/commands': { data: mcpTokenFixture({ engine_id: 2, name: 'Server', commands: ['project_list'] }) },
      'PUT /mcp-tokens/7/revoke': () => {
        tokens = [{ ...laptop, revoked_at: '2026-11-25T10:00:00Z' }, server]
        return { data: tokens[0] }
      },
      'DELETE /mcp-tokens/7': { data: { id: 7 } },
    })
    const { wrapper } = await mountSettings('/my-account?tab=api', innerWidth)
    const mcp = el('api-tokens-mcp')!
    expect(el('api-token-1:7', mcp)!.tagName).toBe(innerWidth === 500 ? 'LI' : 'TR')
    expect(text('api-token-name', el('api-token-1:7', mcp)!)).toBe('Laptop')
    expect(text('api-token-name', el('api-token-2:7', mcp)!)).toBe('Server')

    await rowAction('mcp', '2:7', 'api-token-edit')
    await check('api-token-access-some', true)
    await check('api-token-permissions-group-read-check', true)
    await click('api-token-submit')
    expect(calls().at(-1)).toEqual(['PUT', '/mcp-tokens/7/commands', { commands: ['project_list'] }, { params: { engine_id: 2 } }])
    expect(text('api-token-permissions', el('api-token-1:7', mcp)!)).toBe('settings.api.tokens.allAllowed')

    await rowAction('mcp', '2:7', 'api-token-activity')
    expect(calls().at(-1)).toEqual(['GET', '/mcp-tokens/activity', { params: { page: 1, token_ids: [7], engine_id: 2 } }])

    await rowAction('mcp', '1:7', 'api-token-revoke')
    await confirm('revoke')
    expect(calls().slice(-2)).toEqual([['PUT', '/mcp-tokens/7/revoke', undefined, { params: { engine_id: 1 } }], ['GET', '/mcp-tokens']])
    expect(text('api-token-status', el('api-token-1:7', mcp)!)).toBe('settings.api.tokens.status.revoked')
    expect(text('api-token-status', el('api-token-2:7', mcp)!)).toBe('settings.api.tokens.status.active')

    await rowAction('mcp', '2:7', 'api-token-delete')
    await confirm('delete')
    expect(calls().at(-1)).toEqual(['DELETE', '/mcp-tokens/7', { params: { engine_id: 2 } }])
    expect(el('api-token-2:7', mcp)).toBeNull()
    expect(el('api-token-1:7', mcp)).not.toBeNull()
    wrapper.unmount()
    window.innerWidth = 1500
  })

  it('reads the MCP tokens again when a new token has the id of another Engine\'s, as its answer names no Engine', async () => {
    let tokens = [mcpTokenFixture({ engine_id: 1, name: 'Laptop' })]
    serve({
      'GET /community/api-access': accessFixture(),
      'GET /mcp-tokens': () => ({ data: tokens }),
      'GET /mcp-tokens/activity': activityPage([]),
      'GET /user-api/projects': { data: [] },
      'POST /mcp-tokens': () => {
        tokens = [...tokens, mcpTokenFixture({ engine_id: 2, name: 'Server' })]
        return { data: { ...mcpTokenFixture({ name: 'Server' }), plain_text_token: 'mcp-secret' } }
      },
    })
    const { wrapper } = await mountSettings()

    await click('api-token-create', el('api-tokens-mcp')!)
    await type('api-token-name', 'Server')
    await click('api-token-submit')
    expect(calls().slice(-2)).toEqual([['POST', '/mcp-tokens', { name: 'Server', expires_in: '90d' }], ['GET', '/mcp-tokens']])
    await check('api-token-confirm', true)
    await click('api-token-continue')

    const mcp = el('api-tokens-mcp')!
    expect(text('api-token-name', el('api-token-1:7', mcp)!)).toBe('Laptop')
    expect(text('api-token-name', el('api-token-2:7', mcp)!)).toBe('Server')
    expect(el('api-token-7', mcp)).toBeNull()
    wrapper.unmount()
  })

  it('creates, changes, revokes and deletes a REST key through the user API\'s /user-api/tokens', async () => {
    let tokens = [tokenFixture()]
    serve({
      'GET /community/api-access': accessFixture(),
      'GET /mcp-tokens': { data: [] },
      'GET /mcp-tokens/activity': activityPage([]),
      'GET /user-api/tokens': () => ({ data: tokens }),
      'GET /user-api/activity': params => activityPage([restActivityFixture({ id: Number(params.page) })], 2),
      'GET /user-api/projects': { data: [] },
      'POST /user-api/tokens': { data: { ...tokenFixture({ id: 5, name: 'CI' }), plain_text_token: 'rest-secret' } },
      'PUT /user-api/tokens/1/permissions': { data: tokenFixture({ permissions: null }) },
      'PUT /user-api/tokens/1/revoke': () => {
        tokens = [tokenFixture({ revoked_at: '2026-11-25T10:00:00Z' })]
        return { data: tokens[0] }
      },
      'DELETE /user-api/tokens/1': { data: { id: 1 } },
    })
    const { wrapper } = await mountSettings('/my-account?tab=api&tokens=rest')
    const rest = el('api-tokens-rest')!

    expect(calls()).toEqual(expect.arrayContaining([['GET', '/user-api/tokens', { params: { kind: 'rest' } }], ['GET', '/user-api/activity', { params: { kind: 'rest', page: 1 } }]]))
    expect(text('api-token-server-url', rest)).toBe('https://panel.test/api')

    await click('api-token-create', rest)
    expect(text('api-token-access-all')).toBe('settings.api.rest.everything')
    await type('api-token-name', 'CI')
    await chooseExpiry(wrapper, '30d')
    await click('api-token-submit')
    expect(calls().at(-1)).toEqual(['POST', '/user-api/tokens', { kind: 'rest', name: 'CI', permissions: null, expires_in: '30d' }])
    expect(text('api-token-example')).toBe('curl -H "Authorization: Bearer rest-secret" https://panel.test/api/projects')
    await check('api-token-confirm', true)
    await click('api-token-continue')

    await rowAction('rest', 1, 'api-token-activity')
    expect(calls().at(-1)).toEqual(['GET', '/user-api/activity', { params: { kind: 'rest', page: 1, token_ids: [1] } }])
    el('api-activity-pagination', rest)!.querySelector<HTMLElement>('[data-page="2"]')!.click()
    await flushPromises()
    expect(calls().at(-1)).toEqual(['GET', '/user-api/activity', { params: { kind: 'rest', page: 2, token_ids: [1] } }])

    await rowAction('rest', 1, 'api-token-edit')
    expect(el<HTMLButtonElement>('api-token-submit')!.disabled).toBe(true)
    await check('api-token-access-some', true)
    await check('api-token-permissions-group-read-check', true)
    await click('api-token-submit')
    expect(calls().at(-1)).toEqual(['PUT', '/user-api/tokens/1/permissions', { permissions: ['GET /projects', 'GET /domains'] }])

    await rowAction('rest', 1, 'api-token-revoke')
    await confirm('revoke')
    expect(calls().slice(-2)).toEqual([['PUT', '/user-api/tokens/1/revoke'], ['GET', '/user-api/tokens', { params: { kind: 'rest' } }]])

    await rowAction('rest', 1, 'api-token-delete')
    await confirm('delete')
    expect(calls().at(-1)).toEqual(['DELETE', '/user-api/tokens/1'])
    expect(calls().some(([, url]) => String(url).startsWith('/community/api-tokens'))).toBe(false)
    wrapper.unmount()
  })
})

describe('Community REST reference over HTTP (the default backend)', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  async function mountDocs () {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/my-account', name: 'my-account', component: { render: () => null } },
        { path: '/my-account/api/docs', name: 'account-api-docs', component: { render: () => null } },
      ],
    })
    await router.push('/my-account/api/docs')
    await router.isReady()
    const wrapper = await mountKit(ApiDocsView, { global: { plugins: [router] } })
    await flushPromises()
    return wrapper
  }

  it('reads the document of <panel>/api and leads back to the REST keys of Settings, API', async () => {
    serve({ 'GET /user-api/openapi.json': { openapi: '3.0.0', info: { title: 'PanelAlpha', version: '1' }, paths: { '/projects': {} } } })
    const wrapper = await mountDocs()

    expect(calls()).toEqual([['GET', '/user-api/openapi.json']])
    const back = wrapper.get('[data-testid="api-docs-reference"] [data-testid="api-docs-back"]')
    expect(back.attributes('href')).toBe('/my-account?tab=api&tokens=rest')
    expect(back.text()).toBe('settings.api.docs.back')
    wrapper.unmount()
  })

  it('keeps the Engine wording of its states', async () => {
    vi.mocked(api.get).mockRejectedValue({ isAxiosError: true, response: { status: 404, data: { message: 'Too old' } } })
    const wrapper = await mountDocs()

    expect(wrapper.get('[data-testid="api-docs-too-old"]').text()).toContain('settings.api.docs.too-old.title')
    wrapper.unmount()
  })
})

import type { VueWrapper } from '@vue/test-utils'
import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
import type { UserApiActivity } from '@/entities/user-api/user-api.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { userCallFixture } from '@/views/account/api-access/user-api.fixtures'
import { accessFixture, accessTokenFixture, activityPage, mcpActivityFixture } from '@/entities/api-access/api-access.fixtures'
import { listTokenActivity } from '@/entities/mcp/mcp.api'
import { listUserApiActivity } from '@/entities/user-api/user-api.api'
import { mountKit } from '@/test/mount-kit'
import ApiActivity from './ApiActivity.vue'

vi.mock('@/entities/user-api/user-api.api', () => ({ listUserApiActivity: vi.fn(), listUserApiProjects: vi.fn() }))
vi.mock('@/entities/mcp/mcp.api', () => ({ listTokenActivity: vi.fn() }))

const width = window.innerWidth

/** A REST call of the user API's log, as `/user-api/activity` answers it. */
function restCall (overrides: Partial<UserApiActivity> = {}): UserApiActivity {
  return userCallFixture({ token_id: 1, token_name: 'Deploy', duration_ms: 85, ...overrides })
}

async function mountActivity (kind: ApiKind, tokens: AccessToken[] = []) {
  setActivePinia(createPinia())
  window.innerWidth = 1500
  const wrapper = await mountKit(ApiActivity, { props: { kind, access: accessFixture(), tokens }, attachTo: document.body })
  await flushPromises()
  return wrapper
}

function cells (wrapper: VueWrapper, id: number): string[] {
  return wrapper.get(`[data-testid="api-activity-row-${id}"]`).findAll('td').map(cell => cell.text())
}

function headers (wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid="api-activity-table"] th').map(cell => cell.text())
}

function select (wrapper: VueWrapper) {
  return wrapper.get('[data-testid="api-activity-filter"]').findComponent({ name: 'VSelect' })
}

describe('ApiActivity MCP', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    window.innerWidth = width
  })

  it('lists the tool calls with time, token, tool label, project, status and error', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([
      mcpActivityFixture({ id: 1 }),
      mcpActivityFixture({ id: 2, tool: 'project_delete', project: null, status: 'error', error_message: 'Project not found' }),
    ]))
    const wrapper = await mountActivity('mcp', [accessTokenFixture({ id: 7, name: 'Cursor' })])

    expect(listTokenActivity).toHaveBeenCalledExactlyOnceWith({ page: 1 })
    expect(headers(wrapper)).toEqual(['time', 'token', 'tool', 'project', 'status', 'error'].map(column => `settings.api.activity.column.${column}`))
    expect(cells(wrapper, 1).slice(1)).toEqual(['Cursor', 'Project list', 'shop', 'settings.api.activity.status.success', ''])
    expect(cells(wrapper, 2).slice(1)).toEqual(['Cursor', 'Project delete', '—', 'settings.api.activity.status.error', 'Project not found'])
    expect(wrapper.get('[data-testid="api-activity-row-2"] [data-testid="api-activity-status"]').classes().join(' ')).toContain('error')
    expect(wrapper.find('[data-testid="api-activity-pagination"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('names an OAuth connection the list does not hold and a deleted token, offers them in the filter by their listed id', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([
      mcpActivityFixture({ id: 1, token_type: 'oauth_grant', token_id: 9, token_name: 'Claude' }),
      mcpActivityFixture({ id: 2, token_id: 5, token_name: 'Old laptop' }),
    ]))
    const wrapper = await mountActivity('mcp', [accessTokenFixture({ id: 7, name: 'Cursor' })])

    expect(cells(wrapper, 1)[1]).toBe('settings.api.activity.connection')
    expect(cells(wrapper, 2)[1]).toBe('settings.api.activity.deletedToken')
    expect(select(wrapper).props('items')).toEqual([
      { value: 'all', title: 'settings.api.activity.allTokens' },
      { value: 'token:7', title: 'Cursor' },
      { value: 'token:9@1', title: 'settings.api.activity.connection' },
      { value: 'token:5@1', title: 'settings.api.activity.deletedToken' },
    ])

    select(wrapper).vm.$emit('update:modelValue', 'token:9@1')
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 1, token_ids: [9], engine_id: 1 })
    wrapper.unmount()
  })

  it('tells two tokens of one id on two Engines apart: their names, the filter and the calls of each', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([
      mcpActivityFixture({ id: 1, token_id: 7, engine_id: 1, token_name: 'Laptop' }),
      mcpActivityFixture({ id: 2, token_id: 7, engine_id: 2, token_name: 'Server' }),
    ]))
    const tokens = [accessTokenFixture({ id: 7, engine_id: 1, name: 'Laptop' }), accessTokenFixture({ id: 7, engine_id: 2, name: 'Server' })]
    const wrapper = await mountActivity('mcp', tokens)

    expect(cells(wrapper, 1)[1]).toBe('Laptop')
    expect(cells(wrapper, 2)[1]).toBe('Server')
    expect(select(wrapper).props('items')).toEqual([
      { value: 'all', title: 'settings.api.activity.allTokens' },
      { value: 'token:7@1', title: 'Laptop' },
      { value: 'token:7@2', title: 'Server' },
    ])

    select(wrapper).vm.$emit('update:modelValue', 'token:7@2')
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 1, token_ids: [7], engine_id: 2 })

    ;(wrapper.vm as unknown as { showToken: (id: number, engineId?: number | null) => void }).showToken(7, 1)
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 1, token_ids: [7], engine_id: 1 })
    expect(select(wrapper).props('modelValue')).toBe('token:7@1')
    wrapper.unmount()
  })

  it('shows the empty state', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([]))
    const wrapper = await mountActivity('mcp')

    expect(wrapper.get('[data-testid="api-activity-empty"]').text()).toContain('settings.api.activity.none')
    expect(wrapper.get('[data-testid="api-activity-empty"]').text()).toContain('settings.api.mcp.activityNoneDesc')
    wrapper.unmount()
  })
})

describe('ApiActivity REST', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    window.innerWidth = width
  })

  it('lists the calls with method badge, path, operation label, status code and duration', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([
      restCall({ id: 1 }),
      restCall({ id: 2, method: 'DELETE', path: '/projects/shop', operation: null, status: '403', duration_ms: 1520 }),
    ]))
    const wrapper = await mountActivity('rest', [accessTokenFixture()])

    expect(headers(wrapper)).toEqual(['time', 'token', 'method', 'path', 'operation', 'status', 'duration'].map(column => `settings.api.activity.column.${column}`))
    expect(cells(wrapper, 1).slice(1)).toEqual(['Deploy', 'GET', '/projects', 'Get projects', '200', '85 ms'])
    expect(cells(wrapper, 2).slice(1)).toEqual(['Deploy', 'DELETE', '/projects/shop', 'DELETE /projects/shop', '403', '1.5 s'])
    expect(wrapper.get('[data-testid="api-activity-row-2"] [data-testid="api-activity-method"]').classes().join(' ')).toContain('error')
    expect(wrapper.get('[data-testid="api-activity-row-2"] [data-testid="api-activity-status"]').classes().join(' ')).toContain('warning')
    wrapper.unmount()
  })

  it('adds a Server column only when the rows went to more than one server', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([restCall({ id: 1, engine_id: 1 }), restCall({ id: 2, engine_id: 2 })]))
    const wrapper = await mountActivity('rest', [accessTokenFixture()])

    expect(headers(wrapper)[2]).toBe('settings.api.activity.column.server')
    expect(cells(wrapper, 2)[2]).toBe('2')
    wrapper.unmount()
  })

  it('keeps the Server column for a row of no server beside the rows of one, as Community always did', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([restCall({ id: 1, engine_id: 1 }), restCall({ id: 2, engine_id: null })]))
    const wrapper = await mountActivity('rest', [accessTokenFixture()])

    expect(headers(wrapper)[2]).toBe('settings.api.activity.column.server')
    expect(cells(wrapper, 1)[2]).toBe('1')
    wrapper.unmount()
  })

  it('pages through the log, 10 a page, and starts again on page 1 for another token', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([restCall()], 3))
    const wrapper = await mountActivity('rest', [accessTokenFixture(), accessTokenFixture({ id: 2, name: 'CI' })])

    const pagination = wrapper.get('[data-testid="api-activity-pagination"]')
    await pagination.get('[data-page="2"]').trigger('click')
    await flushPromises()
    expect(listUserApiActivity).toHaveBeenLastCalledWith('rest', { page: 2 })

    select(wrapper).vm.$emit('update:modelValue', 'token:2')
    await flushPromises()
    expect(listUserApiActivity).toHaveBeenLastCalledWith('rest', { page: 1, token_ids: [2] })
    expect(select(wrapper).props('modelValue')).toBe('token:2')
    wrapper.unmount()
  })

  it('filters to one token on showToken', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([restCall()]))
    const wrapper = await mountActivity('rest', [accessTokenFixture({ id: 4 })])

    ;(wrapper.vm as unknown as { showToken: (id: number) => void }).showToken(4)
    await flushPromises()

    expect(listUserApiActivity).toHaveBeenLastCalledWith('rest', { page: 1, token_ids: [4] })
    expect(select(wrapper).props('modelValue')).toBe('token:4')
    wrapper.unmount()
  })

  it('shows a load error with its own retry', async () => {
    vi.mocked(listUserApiActivity).mockRejectedValueOnce({ response: { status: 500, data: { message: 'Broken' } } }).mockResolvedValue(activityPage([restCall()]))
    const wrapper = await mountActivity('rest')

    expect(wrapper.get('[data-testid="api-activity-error"]').text()).toContain('Broken')
    await wrapper.get('[data-testid="api-activity-retry"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="api-activity-row-1"]').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('ApiActivity cards and stale answers', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('shows a call as a card on a narrow screen', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([mcpActivityFixture({ id: 1 })]))
    setActivePinia(createPinia())
    window.innerWidth = 500
    const wrapper = await mountKit(ApiActivity, { props: { kind: 'mcp', access: accessFixture(), tokens: [accessTokenFixture({ id: 7, name: 'Cursor' })] }, attachTo: document.body })
    await flushPromises()

    const card = wrapper.get('li[data-testid="api-activity-row-1"]')
    expect(card.findAll('.api-activity-card__field').map(field => field.find('.api-activity-card__label').text())[1]).toBe('settings.api.activity.column.token')
    expect(card.text()).toContain('Cursor')
    wrapper.unmount()
  })

  it('keeps the answer of the latest read, and reads nothing for the page it is on', async () => {
    let answerFirst: (page: ReturnType<typeof activityPage>) => void = () => {}
    vi.mocked(listTokenActivity)
      .mockReturnValueOnce(new Promise(resolve => {
        answerFirst = resolve as typeof answerFirst
      }))
      .mockResolvedValue(activityPage([mcpActivityFixture({ id: 2 })], 3))
    const wrapper = await mountActivity('mcp')

    select(wrapper).vm.$emit('update:modelValue', 'token:7@1')
    await flushPromises()
    answerFirst(activityPage([mcpActivityFixture({ id: 1 })]))
    await flushPromises()
    expect(wrapper.find('[data-testid="api-activity-row-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="api-activity-row-2"]').exists()).toBe(true)

    const calls = vi.mocked(listTokenActivity).mock.calls.length
    wrapper.findAllComponents({ name: 'DataIteratorFooter' })[0]!.vm.$emit('update:page', 1)
    await flushPromises()
    expect(listTokenActivity).toHaveBeenCalledTimes(calls)
    wrapper.unmount()
  })
})

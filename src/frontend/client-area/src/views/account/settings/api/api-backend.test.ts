import type { ApiBackend } from './api-backend'
import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, provide } from 'vue'
import { activityPage } from '@/entities/api-access/api-access.fixtures'
import { CONNECT_AI_TOKENS } from '@/entities/api-access/token-api'
import { listTokenActivity } from '@/entities/mcp/mcp.api'
import { listUserApiActivity, listUserApiTokens } from '@/entities/user-api/user-api.api'
import { acrossServers } from './api-activity'
import { API_BACKEND, COMMUNITY_API_BACKEND, useApiBackend } from './api-backend'
import { getUserApiDocs } from './docs/api-docs.api'

vi.mock('@/entities/user-api/user-api.api', () => ({ listUserApiTokens: vi.fn(), listUserApiActivity: vi.fn(), listUserApiProjects: vi.fn() }))
vi.mock('@/entities/mcp/mcp.api', () => ({ listTokenActivity: vi.fn() }))

/** The backend a piece reads in `setup`, under a parent that provides `provided` (or nothing). */
function backendUnder (provided?: ApiBackend): ApiBackend {
  let seen: ApiBackend | null = null
  const Piece = defineComponent({
    setup () {
      seen = useApiBackend()
      return () => null
    },
  })
  const Page = defineComponent({
    setup () {
      if (provided) {
        provide(API_BACKEND, provided)
      }
      return () => h(Piece)
    },
  })
  mount(Page).unmount()
  return seen!
}

describe('COMMUNITY_API_BACKEND', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('is the owner\'s API tab: Connect AI\'s MCP tokens, the owner\'s REST keys of the user API and the reference of <panel>/api', () => {
    expect(COMMUNITY_API_BACKEND.tokens.mcp).toBe(CONNECT_AI_TOKENS)
    expect(COMMUNITY_API_BACKEND.permissionField).toEqual({ mcp: 'commands', rest: 'permissions' })
    expect(COMMUNITY_API_BACKEND.acrossServers).toBe(acrossServers)
    expect(COMMUNITY_API_BACKEND.docs.load).toBe(getUserApiDocs)
    expect(COMMUNITY_API_BACKEND.docs.back).toEqual({ name: 'my-account', query: { tab: 'api', tokens: 'rest' } })
  })

  it('reads the REST keys and their calls from the user API, the MCP calls from Connect AI\'s log', async () => {
    vi.mocked(listUserApiTokens).mockResolvedValue([])
    vi.mocked(listUserApiActivity).mockResolvedValue(activityPage([]))
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([]))

    await COMMUNITY_API_BACKEND.tokens.rest.list()
    await COMMUNITY_API_BACKEND.activity('rest', 'token:1', 2)
    await COMMUNITY_API_BACKEND.activity('mcp', 'all', 1)

    expect(listUserApiTokens).toHaveBeenCalledExactlyOnceWith('rest')
    expect(listUserApiActivity).toHaveBeenCalledExactlyOnceWith('rest', { page: 2, token_ids: [1] })
    expect(listTokenActivity).toHaveBeenCalledExactlyOnceWith({ page: 1 })
  })

  it('keeps every text key as it is', () => {
    for (const key of ['settings.api.rest.everythingNote', 'settings.api.docs.too-old.title', 'settings.api.docs.back', 'anything']) {
      expect(COMMUNITY_API_BACKEND.text(key)).toBe(key)
    }
  })
})

describe('useApiBackend', () => {
  it('is the Community backend when the page provides none', () => {
    expect(backendUnder()).toBe(COMMUNITY_API_BACKEND)
  })

  it('is the backend the page provides', () => {
    const paid: ApiBackend = { ...COMMUNITY_API_BACKEND, text: key => `paid.${key}` }
    expect(backendUnder(paid)).toBe(paid)
  })
})

import type { ApiBackend } from '@/views/account/settings/api/api-backend'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { API_BACKEND } from '@/views/account/settings/api/api-backend'
import { accessFixture } from '@/entities/api-access/api-access.fixtures'
import { mountKit } from '@/test/mount-kit'
import ApiAccessActivity from './ApiAccessActivity.vue'
import { USER_API_BACKEND } from './user-api-backend'

// The Activity tab on its own, over a fake backend: what the page never does to it (take its focus away) leaves it as it is.

const list = vi.fn<ApiBackend['tokens']['rest']['list']>()
const activity = vi.fn<ApiBackend['activity']>()

const BACKEND: ApiBackend = {
  ...USER_API_BACKEND,
  tokens: { rest: { ...USER_API_BACKEND.tokens.rest, list }, mcp: { ...USER_API_BACKEND.tokens.mcp, list } },
  activity,
}

describe('ApiAccessActivity', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    list.mockResolvedValue([])
    activity.mockResolvedValue({ entries: [], lastPage: 1 })
  })

  it('keeps the token\'s calls open when its focus is taken away', async () => {
    setActivePinia(createPinia())
    const wrapper = await mountKit(ApiAccessActivity, {
      props: { access: accessFixture(), kinds: ['rest', 'mcp'], focus: { kind: 'mcp', id: 5, seq: 1 } },
      global: { provide: { [API_BACKEND as symbol]: BACKEND } },
    })
    await flushPromises()
    expect(list).toHaveBeenCalledOnce()
    expect(activity).toHaveBeenCalledExactlyOnceWith('mcp', 'token:5', 1)

    await wrapper.setProps({ focus: null })
    await flushPromises()

    expect(list).toHaveBeenCalledOnce()
    expect(activity).toHaveBeenCalledOnce()
    expect(wrapper.findComponent({ name: 'ApiActivity' }).props()).toMatchObject({ kind: 'mcp', token: 5 })
    wrapper.unmount()
  })
})

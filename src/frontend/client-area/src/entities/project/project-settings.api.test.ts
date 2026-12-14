import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { CLOUDFLARE_TOKEN_KEY, deleteProjectSetting, isProjectSettingSet, listProjectSettings, setProjectSetting } from './project-settings.api'

vi.mock('@/shared/api/client', () => ({ api: { delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const token = { key: CLOUDFLARE_TOKEN_KEY, value: null, set: true, secret: true }
const other = { key: 'persist-paths', value: null, set: false, secret: false }

describe('project-settings.api', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
    vi.mocked(api.put).mockReset()
    vi.mocked(api.delete).mockReset()
  })

  it('reads the list from data.data or from a bare list', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [token, other] } })
    await expect(listProjectSettings(9)).resolves.toEqual([token, other])
    expect(api.get).toHaveBeenCalledWith('/instances/9/settings')

    vi.mocked(api.get).mockResolvedValueOnce({ data: [other] })
    await expect(listProjectSettings(9)).resolves.toEqual([other])

    vi.mocked(api.get).mockResolvedValueOnce({ data: {} })
    await expect(listProjectSettings(9)).resolves.toEqual([])
  })

  it('says a key is set only when the list has it with set true', () => {
    expect(isProjectSettingSet([token, other], CLOUDFLARE_TOKEN_KEY)).toBe(true)
    expect(isProjectSettingSet([other], CLOUDFLARE_TOKEN_KEY)).toBe(false)
    expect(isProjectSettingSet([{ ...token, set: false }], CLOUDFLARE_TOKEN_KEY)).toBe(false)
  })

  it('puts the value under the key', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: {} })
    await setProjectSetting(9, CLOUDFLARE_TOKEN_KEY, 'abc')
    expect(api.put).toHaveBeenCalledWith('/instances/9/settings/cloudflare-api-token', { value: 'abc' })
  })

  it('returns the redeploy task of a changed workload, null otherwise', async () => {
    vi.mocked(api.put).mockResolvedValueOnce({ data: { data: { task_id: 41 } } })
    await expect(setProjectSetting(9, 'workload', 'worker')).resolves.toEqual({ taskId: 41 })

    vi.mocked(api.put).mockResolvedValueOnce({ data: { data: {} } })
    await expect(setProjectSetting(9, 'serve', 'spa')).resolves.toEqual({ taskId: null })

    vi.mocked(api.put).mockResolvedValueOnce({ data: undefined })
    await expect(setProjectSetting(9, 'serve', 'spa')).resolves.toEqual({ taskId: null })
  })

  it('deletes the key, with ?force=true only when asked', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: {} })
    await deleteProjectSetting(9, CLOUDFLARE_TOKEN_KEY)
    await deleteProjectSetting(9, CLOUDFLARE_TOKEN_KEY, { force: true })
    expect(api.delete).toHaveBeenNthCalledWith(1, '/instances/9/settings/cloudflare-api-token')
    expect(api.delete).toHaveBeenNthCalledWith(2, '/instances/9/settings/cloudflare-api-token?force=true')
  })
})

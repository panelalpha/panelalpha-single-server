import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { checkSkillUpdates, getConsoleSettings, listModels, removeConsoleKey, updateConsoleSettings, updateSkillUpdates } from './ai-console-settings.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

describe('ai-console-settings.api', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('getConsoleSettings GETs /ai-console and unwraps data', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { can_configure: true } } })
    await expect(getConsoleSettings()).resolves.toEqual({ can_configure: true })
    expect(api.get).toHaveBeenCalledWith('/ai-console')
  })

  it('updateConsoleSettings PUTs /ai-console/settings with the input', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { can_configure: true } } })
    const input = { driver: 'anthropic', model: 'claude', api_key: 'k', vision: false }
    await expect(updateConsoleSettings(input)).resolves.toEqual({ can_configure: true })
    expect(api.put).toHaveBeenCalledWith('/ai-console/settings', input)
  })

  it('listModels GETs the saved provider\'s models, or POSTs what the form holds', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [{ id: 'gpt-5', context_length: 400_000 }] } })
    await expect(listModels()).resolves.toEqual([{ id: 'gpt-5', context_length: 400_000 }])
    expect(api.get).toHaveBeenCalledWith('/ai-console/models')

    vi.mocked(api.post).mockResolvedValueOnce({ data: {} })
    const input = { driver: 'ollama', url: 'http://localhost:11434', refresh: true }
    await expect(listModels(input)).resolves.toEqual([])
    expect(api.post).toHaveBeenCalledWith('/ai-console/models', input)
  })

  it('removeConsoleKey DELETEs /ai-console/settings/key and unwraps the new state', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: { data: { can_configure: true } } })
    await expect(removeConsoleKey()).resolves.toEqual({ can_configure: true })
    expect(api.delete).toHaveBeenCalledWith('/ai-console/settings/key')
  })

  it('updateSkillUpdates PUTs /ai-console/skills with the switch and unwraps data', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { can_configure: true } } })
    await expect(updateSkillUpdates(false)).resolves.toEqual({ can_configure: true })
    expect(api.put).toHaveBeenCalledWith('/ai-console/skills', { updates: false })
  })

  it('checkSkillUpdates POSTs /ai-console/skills/sync and answers the state and how it ended', async () => {
    const result = { status: 'unchanged', message: 'The skills are up to date (abc1234).', commit: 'abc1234' }
    vi.mocked(api.post).mockResolvedValue({ data: { data: { can_configure: true }, result } })
    await expect(checkSkillUpdates()).resolves.toEqual({ state: { can_configure: true }, result })
    expect(api.post).toHaveBeenCalledWith('/ai-console/skills/sync')
  })
})

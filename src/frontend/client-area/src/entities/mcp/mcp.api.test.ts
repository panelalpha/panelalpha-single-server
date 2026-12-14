import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createToken, deleteToken, getOAuthAuthorization, listTokenActivity, listTokens, revokeToken, saveOAuthChoice, updateTokenCommands } from '@/entities/mcp/mcp.api'
import { api } from '@/shared/api/client'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

describe('connect-ai.api', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('listTokens GETs /mcp-tokens and unwraps data', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: [{ id: 1 }] } })
    await expect(listTokens()).resolves.toEqual([{ id: 1 }])
    expect(api.get).toHaveBeenCalledWith('/mcp-tokens')
  })

  it('listTokens tolerates a missing data array', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: {} })
    await expect(listTokens()).resolves.toEqual([])
  })

  it('createToken POSTs the trimmed name and returns the created token', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 2, plain_text_token: 'secret' } } })
    await expect(createToken('  Laptop ')).resolves.toEqual({ id: 2, plain_text_token: 'secret' })
    expect(api.post).toHaveBeenCalledWith('/mcp-tokens', { name: 'Laptop' })
  })

  it('createToken sends the picked commands when given', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 3, plain_text_token: 'secret' } } })
    await createToken('CI', ['project_list'])
    expect(api.post).toHaveBeenCalledWith('/mcp-tokens', { name: 'CI', commands: ['project_list'] })
  })

  it('createToken limits the token to the projects given, and sends no limit for every project', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 3, plain_text_token: 'secret' } } })
    await createToken('CI', undefined, '30d', ['shop'])
    expect(api.post).toHaveBeenLastCalledWith('/mcp-tokens', { name: 'CI', expires_in: '30d', projects: ['shop'] })
    await createToken('CI', undefined, '30d', null)
    expect(api.post).toHaveBeenLastCalledWith('/mcp-tokens', { name: 'CI', expires_in: '30d' })
  })

  it('createToken sends the expiry when given, null for never', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { id: 3, plain_text_token: 'secret' } } })
    await createToken('CI', undefined, '30d')
    expect(api.post).toHaveBeenLastCalledWith('/mcp-tokens', { name: 'CI', expires_in: '30d' })
    await createToken('CI', ['project_list'], null)
    expect(api.post).toHaveBeenLastCalledWith('/mcp-tokens', { name: 'CI', commands: ['project_list'], expires_in: null })
  })

  it('updateTokenCommands PUTs the commands of one token and unwraps data', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { id: 7, commands: null } } })
    await expect(updateTokenCommands(7, null)).resolves.toEqual({ id: 7, commands: null })
    expect(api.put).toHaveBeenCalledWith('/mcp-tokens/7/commands', { commands: null })
  })

  it('listTokenActivity GETs the panel\'s MCP activity for the given tokens', async () => {
    const body = { data: [{ id: 1 }], meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 } }
    vi.mocked(api.get).mockResolvedValue({ data: body })
    await expect(listTokenActivity({ page: 1, token_ids: [7] })).resolves.toBe(body)
    expect(api.get).toHaveBeenCalledWith('/mcp-tokens/activity', { params: { page: 1, token_ids: [7] } })
  })

  it('revokeToken PUTs /mcp-tokens/{id}/revoke', async () => {
    vi.mocked(api.put).mockResolvedValue({})
    await revokeToken(7)
    expect(api.put).toHaveBeenCalledWith('/mcp-tokens/7/revoke')
  })

  it('deleteToken DELETEs /mcp-tokens/{id}', async () => {
    vi.mocked(api.delete).mockResolvedValue({})
    await deleteToken(7)
    expect(api.delete).toHaveBeenCalledWith('/mcp-tokens/7')
  })

  it('updateTokenCommands names the token\'s Engine with ?engine_id= when the list gave one', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { id: 7, engine_id: 2, commands: ['project_list'] } } })
    await expect(updateTokenCommands(7, ['project_list'], 2)).resolves.toEqual({ id: 7, engine_id: 2, commands: ['project_list'] })
    expect(api.put).toHaveBeenCalledWith('/mcp-tokens/7/commands', { commands: ['project_list'] }, { params: { engine_id: 2 } })
    await updateTokenCommands(7, null, null)
    expect(api.put).toHaveBeenLastCalledWith('/mcp-tokens/7/commands', { commands: null })
  })

  it('revokeToken names the token\'s Engine with ?engine_id= when the list gave one, and sends none without it', async () => {
    vi.mocked(api.put).mockResolvedValue({})
    await revokeToken(7, 2)
    expect(api.put).toHaveBeenLastCalledWith('/mcp-tokens/7/revoke', undefined, { params: { engine_id: 2 } })
    await revokeToken(7, null)
    expect(api.put).toHaveBeenLastCalledWith('/mcp-tokens/7/revoke')
  })

  it('deleteToken names the token\'s Engine with ?engine_id= when the list gave one, and sends none without it', async () => {
    vi.mocked(api.delete).mockResolvedValue({})
    await deleteToken(7, 1)
    expect(api.delete).toHaveBeenLastCalledWith('/mcp-tokens/7', { params: { engine_id: 1 } })
    await deleteToken(7, undefined)
    expect(api.delete).toHaveBeenLastCalledWith('/mcp-tokens/7')
  })

  it('listTokenActivity names the Engine of the filtered token', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: [], meta: {} } })
    await listTokenActivity({ page: 2, token_ids: [7], engine_id: 2 })
    expect(api.get).toHaveBeenLastCalledWith('/mcp-tokens/activity', { params: { page: 2, token_ids: [7], engine_id: 2 } })
    await listTokenActivity({ page: 1, engine_id: 2 })
    expect(api.get).toHaveBeenLastCalledWith('/mcp-tokens/activity', { params: { page: 1 } })
  })

  it('getOAuthAuthorization GETs the Community consent request and unwraps data', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { client_name: 'Claude' } } })
    await expect(getOAuthAuthorization()).resolves.toEqual({ client_name: 'Claude' })
    expect(api.get).toHaveBeenCalledWith('/community/mcp-oauth/authorization')
  })

  it('saveOAuthChoice POSTs the choice for the pending request', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: '' })
    await saveOAuthChoice('auth-token', { projects: ['shop'], access: 'read', areas: ['projects'] })
    expect(api.post).toHaveBeenCalledWith('/community/mcp-oauth/authorization', { auth_token: 'auth-token', projects: ['shop'], access: 'read', areas: ['projects'] })
  })

  it('saveOAuthChoice sends the single commands when picked', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: '' })
    await saveOAuthChoice('auth-token', { projects: null, access: 'full', areas: ['projects'], commands: ['project_list'] })
    expect(api.post).toHaveBeenCalledWith('/community/mcp-oauth/authorization', { auth_token: 'auth-token', projects: null, access: 'full', areas: ['projects'], commands: ['project_list'] })
  })

  it('saveOAuthChoice leaves the areas out when the Engine offers no tool choice', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: '' })
    await saveOAuthChoice('auth-token', { projects: null, access: 'full', areas: null })
    expect(api.post).toHaveBeenCalledWith('/community/mcp-oauth/authorization', { auth_token: 'auth-token', projects: null, access: 'full' })
  })
})

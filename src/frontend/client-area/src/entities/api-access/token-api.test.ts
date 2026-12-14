import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createToken, deleteToken, listTokens, revokeToken, updateTokenCommands } from '@/entities/mcp/mcp.api'
import { accessTokenFixture, mcpTokenFixture } from './api-access.fixtures'
import { CONNECT_AI_TOKENS, fromMcpToken, sameToken, tokenKey } from './token-api'

vi.mock('@/entities/mcp/mcp.api', () => ({
  listTokens: vi.fn(),
  createToken: vi.fn(),
  updateTokenCommands: vi.fn(),
  revokeToken: vi.fn(),
  deleteToken: vi.fn(),
}))

describe('token-api MCP', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('lists the Connect AI tokens with their commands and expiry; an older panel without them is everything, no expiry', async () => {
    vi.mocked(listTokens).mockResolvedValue([mcpTokenFixture({ commands: ['project_list'], expires_at: '2027-01-01T00:00:00Z' })])
    await expect(CONNECT_AI_TOKENS.list()).resolves.toEqual([accessTokenFixture({ id: 7, name: 'Cursor', permissions: ['project_list'], expires_at: '2027-01-01T00:00:00Z' })])

    const { commands: _commands, expires_at: _expires, ...old } = mcpTokenFixture()
    expect(fromMcpToken(old)).toEqual(accessTokenFixture({ id: 7, name: 'Cursor' }))
  })

  it('creates with the commands and the expiry, leaving commands out for everything', async () => {
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture(), plain_text_token: 'secret' })

    await expect(CONNECT_AI_TOKENS.create({ name: 'CI', permissions: null, expires_in: '90d', projects: null })).resolves.toMatchObject({ id: 7, plain_text_token: 'secret', permissions: null, projects: null })
    expect(createToken).toHaveBeenLastCalledWith('CI', undefined, '90d', null)

    await CONNECT_AI_TOKENS.create({ name: 'CI', permissions: ['project_list'], expires_in: null, projects: null })
    expect(createToken).toHaveBeenLastCalledWith('CI', ['project_list'], null, null)
  })

  it('creates a token limited to the projects picked, and lists its projects', async () => {
    vi.mocked(createToken).mockResolvedValue({ ...mcpTokenFixture({ projects: ['shop'] }), plain_text_token: 'secret' })

    await expect(CONNECT_AI_TOKENS.create({ name: 'CI', permissions: null, expires_in: '90d', projects: ['shop'] })).resolves.toMatchObject({ projects: ['shop'] })
    expect(createToken).toHaveBeenLastCalledWith('CI', undefined, '90d', ['shop'])
  })

  it('changes the commands, revokes and deletes through /mcp-tokens', async () => {
    vi.mocked(updateTokenCommands).mockResolvedValue(mcpTokenFixture({ commands: null }))
    vi.mocked(revokeToken).mockResolvedValue()
    vi.mocked(deleteToken).mockResolvedValue()

    await expect(CONNECT_AI_TOKENS.updatePermissions(7, null)).resolves.toMatchObject({ id: 7, permissions: null })
    await CONNECT_AI_TOKENS.revoke(7)
    await CONNECT_AI_TOKENS.remove(7)
    expect(updateTokenCommands).toHaveBeenCalledExactlyOnceWith(7, null, undefined)
    expect(revokeToken).toHaveBeenCalledExactlyOnceWith(7, undefined)
    expect(deleteToken).toHaveBeenCalledExactlyOnceWith(7, undefined)
  })

  it('names the token\'s Engine on every token route when the list gave one', async () => {
    vi.mocked(updateTokenCommands).mockResolvedValue(mcpTokenFixture({ engine_id: 2, commands: ['project_list'] }))
    vi.mocked(revokeToken).mockResolvedValue()
    vi.mocked(deleteToken).mockResolvedValue()

    await expect(CONNECT_AI_TOKENS.updatePermissions(7, ['project_list'], 2)).resolves.toMatchObject({ id: 7, engine_id: 2, permissions: ['project_list'] })
    await CONNECT_AI_TOKENS.revoke(7, 2)
    await CONNECT_AI_TOKENS.remove(7, 2)
    expect(updateTokenCommands).toHaveBeenCalledExactlyOnceWith(7, ['project_list'], 2)
    expect(revokeToken).toHaveBeenCalledExactlyOnceWith(7, 2)
    expect(deleteToken).toHaveBeenCalledExactlyOnceWith(7, 2)
  })

  it('keeps a token\'s Engine, and adds none where the panel names none', () => {
    expect(fromMcpToken(mcpTokenFixture({ engine_id: 2 }))).toEqual(accessTokenFixture({ id: 7, name: 'Cursor', engine_id: 2 }))
    expect(fromMcpToken(mcpTokenFixture({ engine_id: null }))).not.toHaveProperty('engine_id')
    expect(fromMcpToken(mcpTokenFixture())).not.toHaveProperty('engine_id')
  })
})

describe('token-api keys', () => {
  it('keys a token row by its Engine and its id, a token of no Engine by the id', () => {
    expect(tokenKey({ id: 7, engine_id: 1 })).toBe('1:7')
    expect(tokenKey({ id: 7, engine_id: 2 })).toBe('2:7')
    expect(tokenKey({ id: 7 })).toBe('7')
  })

  it('takes the same id on two Engines for two tokens', () => {
    expect(sameToken({ id: 7, engine_id: 1 }, { id: 7, engine_id: 2 })).toBe(false)
    expect(sameToken({ id: 7, engine_id: 1 }, { id: 7, engine_id: 1 })).toBe(true)
    expect(sameToken({ id: 7 }, { id: 7, engine_id: 1 })).toBe(true)
  })
})

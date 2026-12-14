import type { McpToken } from '@/entities/mcp/mcp.api'
import { describe, expect, it } from 'vitest'
import { hasActiveToken, mcpTokenKey, mcpTokenStatus, sameMcpToken } from '@/entities/mcp/mcp-tokens'

const token = (revoked_at: string | null): McpToken => ({ id: 1, name: 'n', last_used_at: null, revoked_at, created_at: '2026-01-01' })

describe('hasActiveToken', () => {
  it('is false for an empty list', () => {
    expect(hasActiveToken([])).toBe(false)
  })
  it('is false when every token is revoked', () => {
    expect(hasActiveToken([token('2026-01-01'), token('2026-01-02')])).toBe(false)
  })
  it('is true when one token is not revoked', () => {
    expect(hasActiveToken([token('2026-01-01'), token(null)])).toBe(true)
  })
  it('is false when the only token that is not revoked has expired (PA-760 F10)', () => {
    const now = new Date('2026-12-08T20:43:01Z')
    expect(hasActiveToken([token('2026-01-01'), { ...token(null), expires_at: '2026-12-08T20:42:58Z' }], now)).toBe(false)
    expect(hasActiveToken([{ ...token(null), expires_at: '2026-12-09T00:00:00Z' }], now)).toBe(true)
  })
})

describe('mcpTokenStatus', () => {
  const now = new Date('2026-12-08T20:43:01Z')

  it('is revoked, expired or active, revoked first', () => {
    expect(mcpTokenStatus({ revoked_at: '2026-12-01T00:00:00Z', expires_at: '2026-12-02T00:00:00Z' }, now)).toBe('revoked')
    expect(mcpTokenStatus({ revoked_at: null, expires_at: '2026-12-08T20:42:58Z' }, now)).toBe('expired')
    expect(mcpTokenStatus({ revoked_at: null, expires_at: '2026-12-09T00:00:00Z' }, now)).toBe('active')
  })

  it('is active without an expiry, also when an older panel leaves it out', () => {
    expect(mcpTokenStatus({ revoked_at: null, expires_at: null }, now)).toBe('active')
    expect(mcpTokenStatus({ revoked_at: null }, now)).toBe('active')
  })
})

describe('mcpTokenKey', () => {
  it('keys a token by its Engine and its id, by the id alone when the panel names no Engine', () => {
    expect(mcpTokenKey({ id: 7, engine_id: 2 })).toBe('2:7')
    expect(mcpTokenKey({ id: 7, engine_id: null })).toBe('7')
    expect(mcpTokenKey({ id: 7 })).toBe('7')
  })

  it('tells apart two tokens of one id on two Engines', () => {
    expect(mcpTokenKey({ id: 7, engine_id: 1 })).not.toBe(mcpTokenKey({ id: 7, engine_id: 2 }))
  })
})

describe('sameMcpToken', () => {
  it('is the same id on the same Engine', () => {
    expect(sameMcpToken({ id: 7, engine_id: 1 }, { id: 7, engine_id: 1 })).toBe(true)
    expect(sameMcpToken({ id: 7, engine_id: 1 }, { id: 7, engine_id: 2 })).toBe(false)
    expect(sameMcpToken({ id: 7, engine_id: 1 }, { id: 8, engine_id: 1 })).toBe(false)
  })

  it('takes an Engine only one of them names as the same', () => {
    expect(sameMcpToken({ id: 7 }, { id: 7, engine_id: 2 })).toBe(true)
    expect(sameMcpToken({ id: 7, engine_id: 2 }, { id: 7, engine_id: null })).toBe(true)
    expect(sameMcpToken({ id: 7 }, { id: 8 })).toBe(false)
  })
})

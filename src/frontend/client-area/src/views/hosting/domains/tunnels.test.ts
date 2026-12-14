import { describe, expect, it } from 'vitest'
import { createBody, DEFAULT_TTL_MINUTES, isPreviewTunnel, needsCloudflareToken, providerOptions, TTL_OPTIONS } from './tunnels'

describe('tunnels', () => {
  it('offers Cloudflare only for a container project', () => {
    expect(providerOptions(false)).toEqual(['panelalpha'])
    expect(providerOptions(true)).toEqual(['panelalpha', 'cloudflare'])
  })

  it('knows the default lifetime is one of the options', () => {
    expect(TTL_OPTIONS.map(option => option.value)).toContain(DEFAULT_TTL_MINUTES)
  })

  it('marks only a preview tunnel as used by Preview', () => {
    expect(isPreviewTunnel({ purpose: 'preview' })).toBe(true)
    expect(isPreviewTunnel({ purpose: 'default' })).toBe(false)
  })

  it('leaves the hostname out when it is empty and trims it otherwise', () => {
    expect(createBody({ provider: 'panelalpha', hostname: '  ', ttl_minutes: 60 })).toEqual({ provider: 'panelalpha', purpose: 'default', ttl_minutes: 60 })
    expect(createBody({ provider: 'cloudflare', hostname: ' shop.example.com ', ttl_minutes: 1440 })).toEqual({
      hostname: 'shop.example.com',
      provider: 'cloudflare',
      purpose: 'default',
      ttl_minutes: 1440,
    })
  })

  it('asks for the token only for Cloudflare with no token stored (an unknown state does not block)', () => {
    expect(needsCloudflareToken('cloudflare', false)).toBe(true)
    expect(needsCloudflareToken('cloudflare', true)).toBe(false)
    expect(needsCloudflareToken('cloudflare', null)).toBe(false)
    expect(needsCloudflareToken('panelalpha', false)).toBe(false)
  })
})

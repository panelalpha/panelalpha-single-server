import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { fetchPlugins } from './instance-plugins.api'
import { fetchThemes } from './instance-themes.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn() },
  apiBaseUrl: () => 'https://api.test/api',
}))

// The list keeps a failed install a while for API callers; the screen shows no row for it.
describe('installed lists and failed installs', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('leaves out a plugin whose install failed and left nothing', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [
      { name: 'akismet', status: 'active', async_status: [] },
      { name: 'no-such-plugin', status: null, async_status: { install: 'failed' } },
      { name: 'hello', status: 'inactive', async_status: { install: 'failed' } },
    ] } })
    expect((await fetchPlugins(5)).map(plugin => plugin.name)).toEqual(['akismet', 'hello'])
  })

  it('leaves out a theme whose install failed and left nothing', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [
      { name: 'twentytwentyfive', status: 'active', async_status: [] },
      { name: 'no-such-theme', status: null, async_status: { install: 'failed' } },
    ] } })
    expect((await fetchThemes(5)).map(theme => theme.name)).toEqual(['twentytwentyfive'])
  })
})

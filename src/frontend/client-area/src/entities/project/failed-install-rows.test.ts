import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { fetchPlugins } from './instance-plugins.api'
import { fetchThemes } from './instance-themes.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn() },
  apiBaseUrl: () => 'https://api.test/api',
}))

// The list keeps a failed install a while. The Plugins and Themes pages show it apart from the installed items, with its reason
// (`usePluginsPage().failedInstalls`, `useThemesPage().failedInstalls`), so both lists keep it.
describe('installed lists and failed installs', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('keeps a plugin whose install failed and left nothing, for the Plugins page to show as a failed install', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [
      { name: 'akismet', status: 'active', async_status: [] },
      { name: 'no-such-plugin', status: null, async_status: { install: 'failed' } },
      { name: 'hello', status: 'inactive', async_status: { install: 'failed' } },
    ] } })
    expect((await fetchPlugins(5)).map(plugin => plugin.name)).toEqual(['akismet', 'no-such-plugin', 'hello'])
  })

  it('keeps a theme whose install failed and left nothing, for the Themes page to show as a failed install', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [
      { name: 'twentytwentyfive', status: 'active', async_status: [] },
      { name: 'no-such-theme', status: null, async_status: { install: 'failed' }, async_message: 'Error: No themes installed.' },
    ] } })
    expect((await fetchThemes(5)).map(theme => theme.name)).toEqual(['twentytwentyfive', 'no-such-theme'])
  })
})

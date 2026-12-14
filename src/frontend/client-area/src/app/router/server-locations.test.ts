import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { routes } from './index'

// nginx (`src/config/nginx.conf`) hands every path that starts with `/api` (`location /api`, a prefix match), `/mcp` and `/ws` to the
// backend before the SPA's `location /`, so a hard load or a refresh of a Client Area page under them is Laravel's 404, not the page.
const SERVER_PREFIXES = ['/api', '/mcp', '/ws']

/** Every path the router serves, children included, as it resolves them (absolute). */
function servedPaths (): string[] {
  return createRouter({ history: createMemoryHistory(), routes }).getRoutes().map(record => record.path)
}

describe('Client Area routes and the server locations', () => {
  it('reads the paths of the whole router, children too', () => {
    const paths = servedPaths()
    expect(paths).toContain('/developer')
    expect(paths).toContain('/my-account/api/docs')
    expect(paths).toContain('/my-server')
  })

  it.each(SERVER_PREFIXES)('serves no page under %s, which nginx sends to the backend', prefix => {
    expect(servedPaths().filter(path => path.toLowerCase().startsWith(prefix))).toEqual([])
  })
})

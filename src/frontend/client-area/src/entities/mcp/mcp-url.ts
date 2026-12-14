import { api } from '@/shared/api/client'

/**
 * `Api.defaults.baseURL` without trailing slashes and without the final `/api`, plus `path`: an address of the panel itself.
 * Legacy sets that base to `VUE_APP_API_URL || //<hostname>[:port]/api`. Next's base is `VITE_API_URL || '/api'`,
 * so a relative base (`/api`, not `//host/api`) is given the same `//<hostname>[:port]` origin legacy has by default.
 *
 * Deviation from legacy: a scheme-less base gets the page protocol. The URL is
 * pasted into MCP and API clients, which need `https://host/mcp`, not `//host/mcp`. A base that already has a scheme is untouched.
 */
export function panelUrl (baseURL: string | undefined, location: Pick<Location, 'hostname' | 'port' | 'protocol'>, path: string): string {
  let base = baseURL || ''
  if (base.startsWith('/') && !base.startsWith('//')) {
    base = `//${location.hostname}${location.port ? `:${location.port}` : ''}${base}`
  }
  if (base.startsWith('//')) {
    base = `${location.protocol}${base}`
  }
  return `${base.replace(/\/+$/, '').replace(/\/api$/, '')}${path}`
}

/** The panel's MCP server: `panelUrl` with `/mcp`. */
export function mcpUrl (baseURL: string | undefined, location: Pick<Location, 'hostname' | 'port' | 'protocol'>): string {
  return panelUrl(baseURL, location, '/mcp')
}

/** The MCP server address shown to the user: `mcpUrl` on the HTTP client's base and the current page location. */
export function mcpServerUrl (): string {
  return mcpUrl(api.defaults.baseURL, window.location)
}

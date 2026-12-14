import type { LocationQueryValue, RouteLocationRaw, RouteRecordRaw } from 'vue-router'

/** The REST reference linked from My Account's API tab, the same address on every panel. */
export const ACCOUNT_API_DOCS_ROUTE = 'account-api-docs'

/** The lists of the API tab a link may open (`?tokens=`): the tokens of a kind, or the activity log where the tab has one. */
const TOKEN_LISTS = new Set(['rest', 'mcp', 'activity'])

/** My Account's API tab, on one of its lists when `tokens` names one. */
export function accountApiLocation (tokens?: LocationQueryValue | LocationQueryValue[]): RouteLocationRaw {
  const list = Array.isArray(tokens) ? tokens[0] : tokens
  return { name: 'my-account', query: list && TOKEN_LISTS.has(list) ? { tab: 'api', tokens: list } : { tab: 'api' } }
}

// The user's REST and MCP keys are My Account's API tab (`account_api`); the old API page (`/developer`, its `?tab=` a list) leads
// there. The REST reference is a page of its own (Scalar lands only in its chunk) wherever `/home` offers it (`api_reference`, which
// an MCP-only user has too: the tab links it whenever it is offered); `meta.offeredArea` sends anyone else away
// (`offered-area-guard.ts`). Not `/api-…`: nginx sends every path that starts with `/api` (and `/mcp`) to the backend, so a hard load
// of such a page would be Laravel's 404 (`server-locations.test.ts`).
export const apiAccessRoutes: RouteRecordRaw[] = [
  {
    path: '/my-account/api/docs',
    name: ACCOUNT_API_DOCS_ROUTE,
    meta: { requiresAuth: true, displayNavbar: true, hideFloatingButton: true, offeredArea: 'api-access-rest', title: 'api-access' },
    component: () => import('@/views/account/api-access/ApiAccessDocsView.vue'),
  },
  {
    path: '/developer',
    redirect: to => accountApiLocation(to.query.tab),
  },
  {
    path: '/developer/docs',
    redirect: { name: ACCOUNT_API_DOCS_ROUTE },
  },
]

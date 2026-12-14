import type { RouteRecordRaw } from 'vue-router'

// Connect AI: the shell tab and the page follow `connect_ai` of `/home` (`meta.capability`, `setup-guard.ts`).
export const connectAiRoutes: RouteRecordRaw[] = [
  {
    path: '/connect-ai',
    name: 'connect-ai',
    component: () => import('@/views/connect-ai/ConnectAiView.vue'),
    // `hideFloatingButton`: at 375 px the mobile Add Project button covers the first card's text.
    meta: { requiresAuth: true, displayNavbar: true, hideFloatingButton: true, capability: 'connect_ai', title: 'connect-ai' },
  },
  {
    // Where the panel offers One-click connect (`connect_ai.oauth`): the consent page of an MCP client's OAuth request (Passport's `/oauth/authorize` sends the browser here). A
    // guest signs in first; the login keeps `?resume=` in `?redirect=`. No navbar: like the session screens, one card.
    path: '/connect-ai/authorize',
    name: 'connect-ai-authorize',
    component: () => import('@/views/connect-ai/McpOAuthConsentView.vue'),
    meta: { requiresAuth: true, displayNavbar: false, capability: 'connect_ai_oauth', title: 'connect-ai' },
  },
]

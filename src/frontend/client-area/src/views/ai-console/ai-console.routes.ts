import type { RouteRecordRaw } from 'vue-router'

// next-only (package `panelalpha/ai-console`): `/ai-console` is the list with a new conversation, `/ai-console/:id` one conversation.
// One record with an optional id, so opening the conversation the first message created keeps the page (and its live turn) mounted.
// Gated like its shell tab (`navbar-rules.ts`) on `home.app.ai_console`: `meta.aiConsole` leads a signed-in user to / where the console is
// off or not installed (`app/router/ai-console-guard.ts`).
// A page of the shell like the others (page frame, shell footer); its console card fills the window and the thread scrolls inside it.
export const aiConsoleRoutes: RouteRecordRaw[] = [
  {
    path: '/ai-console/:id?',
    name: 'ai-console',
    component: () => import('@/views/ai-console/AiConsoleView.vue'),
    meta: { requiresAuth: true, displayNavbar: true, title: 'ai-console', aiConsole: true },
  },
]

import type { HomeResponse } from '@/shared/session/session.api'

/**
 * The AI Console's pages (`meta.aiConsole`) are there only where `/home` turns the console on (`app.ai_console`: package
 * `panelalpha/ai-console`, which an edition may leave out and `AI_CONSOLE_ENABLED=false` turns off). Elsewhere a signed-in user is led
 * to `/`, the start page (`root-redirect.ts`), as the navbar shows no tab for it. A guest is left to the auth guard: `/home` names the
 * flag only to a signed-in user, who comes back to the address after signing in. Nothing while `/home` is unknown (an offline boot).
 */
export interface AiConsoleRouteLike {
  matched: ReadonlyArray<{ meta: Record<string, unknown> }>
}

export function resolveAiConsoleRedirect (
  to: AiConsoleRouteLike,
  home: Pick<HomeResponse, 'app'> | null | undefined,
  hasUser: boolean,
): { path: '/' } | undefined {
  if (!hasUser || !home?.app || !to.matched.some(record => record.meta.aiConsole === true)) {
    return undefined
  }
  return home.app.ai_console === true ? undefined : { path: '/' }
}

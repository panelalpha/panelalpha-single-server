import { preferredSpaBase } from '@/shared/session/preferred-spa-base'

/**
 * Where `/` leads: `/projects` in every edition, resolved in `router.beforeEach`.
 */
export function resolveRootRedirect (
  to: { name?: string | symbol | null },
): { path: '/projects', replace: true } | undefined {
  return to.name === 'home' ? { path: preferredSpaBase(), replace: true } : undefined
}

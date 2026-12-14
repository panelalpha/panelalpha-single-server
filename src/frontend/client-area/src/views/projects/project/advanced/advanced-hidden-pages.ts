// Advanced pages hidden on purpose, keyed by the
// last path segment of the route. None is hidden now: the app Users page (`users`) is offered to every app that is not WordPress
// (see `advanced-sidebar-items.ts`), and Copy Project follows the plan flag and the privilege in every edition.
export const ADVANCED_HIDDEN_PAGES: readonly string[] = []

export function isAdvancedPageHidden (segment: string): boolean {
  return ADVANCED_HIDDEN_PAGES.includes(segment)
}

/** The hidden page named by an Advanced route path, or `null` (a trailing slash is allowed, deeper paths are not). */
export function hiddenAdvancedPageOf (path: string | undefined): string | null {
  const match = /^\/(?:projects|instances)\/[^/]+\/advanced\/([^/]+)\/?$/.exec(path ?? '')
  return match && isAdvancedPageHidden(match[1]!) ? match[1]! : null
}

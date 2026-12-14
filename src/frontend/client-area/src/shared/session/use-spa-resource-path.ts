import { spaResourcePath } from '@/shared/api/resource-paths'

/** The SPA path of a resource (`/projects/...` in every edition), as a composable. */
export function useSpaResourcePath () {
  function spaPath (rest: string | number): string {
    return spaResourcePath(rest)
  }

  /**
   * Target of the "manage" overlay and button: `/projects/:id`, which the router sends on to `general` (app-lite
   * `$spaResourcePath(instance.id)`; the old app opened `/instances/:id/general`, the same page).
   */
  function managePath (id: string | number): string {
    return spaPath(id)
  }

  return { spaPath, managePath }
}

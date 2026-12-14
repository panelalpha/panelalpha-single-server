import { computed, type ComputedRef } from 'vue'
import { capabilities, type HomeCapabilities } from './capabilities'
import { useSessionStore } from './session.store'

/** The capabilities of the session's `/home` (`app.capabilities`), as a computed map. */
export function useCapabilities (): ComputedRef<HomeCapabilities> {
  const session = useSessionStore()
  return computed(() => capabilities(session.home))
}

import { onScopeDispose, type Ref, ref } from 'vue'

/** How long a saved row keeps the `highlight` class. */
export const ROW_HIGHLIGHT_MS = 1000

/**
 * The row saved last, for the table's `highlight` class: `highlight(row)` marks it, and it goes back to `empty` after
 * `ROW_HIGHLIGHT_MS`. A second save restarts the time.
 */
export function useRowHighlight<T> (empty: T) {
  const highlighted = ref(empty) as Ref<T>
  let timer: ReturnType<typeof setTimeout> | undefined

  function highlight (next: T): void {
    highlighted.value = next
    clearTimeout(timer)
    timer = setTimeout(() => {
      highlighted.value = empty
    }, ROW_HIGHLIGHT_MS)
  }

  onScopeDispose(() => {
    clearTimeout(timer)
  })

  return { highlighted, highlight }
}

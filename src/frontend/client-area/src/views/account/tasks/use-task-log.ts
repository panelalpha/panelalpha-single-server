import type { FreeTaskLogLine } from './tasks.api'
import type { Ref } from 'vue'
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { getErrorMessage } from '@/shared/api/error-message'
import { getFreeTaskLog } from './tasks.api'

/** Pages read in one go when the row opens (the Engine answers up to 500 lines a page). */
export const TASK_LOG_MAX_PAGES = 10
/** How often the log of a queued or running task is read again. */
export const TASK_LOG_POLL_MS = 5000

const ACTIVE = new Set(['queued', 'running'])

/**
 * The log of the open task row: read when the row opens, page after page, and then followed every few seconds while the task is
 * queued or running (only the lines after the last one). A failed read keeps the lines already shown and the message.
 */
export function useTaskLog (taskId: () => number | string, initialStatus: () => string): {
  lines: Ref<FreeTaskLogLine[]>
  loading: Ref<boolean>
  error: Ref<string | null>
} {
  const lines = ref<FreeTaskLogLine[]>([])
  const loading = ref(true)
  const error = ref<string | null>(null)
  let afterId = 0
  let status = initialStatus()
  let timer: ReturnType<typeof setTimeout> | undefined
  let stopped = false

  async function readNew (): Promise<void> {
    for (let page = 0; page < TASK_LOG_MAX_PAGES && !stopped; page++) {
      const result = await getFreeTaskLog(taskId(), afterId)
      status = result.status ?? status
      lines.value = [...lines.value, ...result.lines]
      const advanced = result.nextAfterId > afterId
      afterId = result.nextAfterId
      if (result.lines.length === 0 || !advanced) {
        return
      }
    }
  }

  async function tick (): Promise<void> {
    try {
      await readNew()
      error.value = null
    } catch (error_) {
      error.value = getErrorMessage(error_)
    } finally {
      loading.value = false
    }
    if (!stopped && ACTIVE.has(status)) {
      timer = setTimeout(() => void tick(), TASK_LOG_POLL_MS)
    }
  }

  onMounted(() => {
    void tick()
  })

  onBeforeUnmount(() => {
    stopped = true
    clearTimeout(timer)
  })

  return { lines, loading, error }
}

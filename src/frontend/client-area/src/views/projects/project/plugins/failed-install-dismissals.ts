// The failed installs a client dismissed on the Plugins and Themes pages. The panel lists a failed install for a short while and
// keeps no "seen" flag, so the dismissal is kept in the browser: per project and item, with the reason it was dismissed for. A
// failure with another reason shows again, and so does any failure after a new install of that item (`forgetDismissal`). Each
// page keeps its own list, so a theme and a plugin of the same name do not hide each other.

// The panel stops listing a failed install after 15 minutes; a day keeps the stored list short.
const KEEP_MS = 24 * 60 * 60 * 1000

interface Dismissal {
  message: string
  at: number
}

type Dismissals = Record<string, Dismissal>

export interface FailedInstallDismissals {
  isDismissed: (projectId: number, name: string, message: string | null | undefined) => boolean
  dismiss: (projectId: number, name: string, message: string | null | undefined) => void
  forgetDismissal: (projectId: number, name: string) => void
}

const keyOf = (projectId: number, name: string): string => `${projectId}:${name}`

/** The dismissals of one page, kept under `storageKey`. */
export function failedInstallDismissals (storageKey: string): FailedInstallDismissals {
  function read (): Dismissals {
    try {
      const parsed: unknown = JSON.parse(localStorage.getItem(storageKey) ?? '{}')
      return parsed && typeof parsed === 'object' ? parsed as Dismissals : {}
    } catch {
      return {}
    }
  }

  function write (dismissals: Dismissals): void {
    const now = Date.now()
    const kept = Object.fromEntries(Object.entries(dismissals).filter(([, entry]) => now - Number(entry?.at) < KEEP_MS))
    try {
      localStorage.setItem(storageKey, JSON.stringify(kept))
    } catch {
      // Storage full or blocked: the dismissal lasts for this page only.
    }
  }

  return {
    isDismissed (projectId, name, message) {
      const entry = read()[keyOf(projectId, name)]
      return entry !== undefined && entry.message === (message ?? '')
    },
    dismiss (projectId, name, message) {
      write({ ...read(), [keyOf(projectId, name)]: { message: message ?? '', at: Date.now() } })
    },
    forgetDismissal (projectId, name) {
      const dismissals = read()
      if (keyOf(projectId, name) in dismissals) {
        const { [keyOf(projectId, name)]: _, ...rest } = dismissals
        write(rest)
      }
    },
  }
}

// The Plugins page.
export const { isDismissed, dismiss, forgetDismissal } = failedInstallDismissals('client-area-dismissed-plugin-installs')

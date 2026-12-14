import type { AppCredentialsPointer } from '@/entities/project/app-credentials.api'
import { defineStore } from 'pinia'
import { reactive, ref, shallowRef } from 'vue'
import { dismissAppCredentials } from '@/entities/project/app-credentials.api'
import { resolveOpenProject } from '@/entities/project/open-project'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { getErrorMessage } from '@/shared/api/error-message'

// The "Access details" popup: the login an app's recipe had the Engine generate, shown when the user opens the project
// ("Open Project", a click on its address). One popup for the whole Client Area (`AccessDetailsPopup`, mounted in the
// shell): an entry point hands over the project and what its click would have done, the popup's "Open Project" saves a
// ticked "Do not show again", closes the popup and does it. A project whose pointer is not offered (no login, no
// privilege, dismissed) never shows it, and its click runs as before.

/** What an entry point knows of the project: its id and its offered pointer (`InstanceResource.appCredentials`). */
export interface AccessDetailsProject {
  id: number | string
  appCredentials: AppCredentialsPointer | null
}

export interface AccessDetailsTarget {
  instanceId: number | string
  pointer: AppCredentialsPointer
}

export const useAccessDetailsPopupStore = defineStore('access-details-popup', () => {
  const alerts = useAlertsStore()

  const open = ref(false)
  const target = shallowRef<AccessDetailsTarget | null>(null)
  // One per showing: the popup's details are mounted afresh, so each showing reads the values again.
  const showing = ref(0)
  // The projects dismissed in this session: the payloads already loaded still carry `dismissed: false`.
  const dismissed = reactive(new Set<string>())
  let held: (() => void) | null = null

  /** The pointer when the popup is offered for the project, else null. */
  function offered (project: AccessDetailsProject | null | undefined): AppCredentialsPointer | null {
    if (!project?.appCredentials || dismissed.has(String(project.id))) {
      return null
    }
    return project.appCredentials
  }

  /**
   * Shows the popup instead of running `action` and returns true, when it is offered for the project; otherwise
   * returns false and runs nothing (the caller goes on as before).
   */
  function intercept (project: AccessDetailsProject | null | undefined, action: () => void): boolean {
    const pointer = offered(project)
    if (!pointer || !project) {
      return false
    }
    target.value = { instanceId: project.id, pointer }
    showing.value += 1
    held = action
    open.value = true
    return true
  }

  /**
   * "Open Project": a panelalpha.online site opens in a new tab, any other gets the host's preview dialog
   * (`openPreview`), as before; the popup comes first when it is offered.
   */
  function openProject (project: AccessDetailsProject & { url?: string | null, domain?: string | null }, openPreview: () => void): void {
    const action = resolveOpenProject(project)
    let run: (() => void) | null = null
    if (action.kind === 'open') {
      run = () => {
        window.open(action.href, '_blank', 'noopener,noreferrer')
      }
    } else if (action.kind === 'preview') {
      run = openPreview
    }
    if (run && !intercept(project, run)) {
      run()
    }
  }

  /**
   * A click on the project's address (`<a :href>`): the popup shows first, and its "Open Project" opens the link in a
   * new tab. Without the popup the click is left alone.
   */
  function interceptLink (event: MouseEvent, project: AccessDetailsProject | null | undefined): void {
    const link = event.currentTarget instanceof HTMLAnchorElement ? event.currentTarget : null
    const href = link?.href
    if (!href || !offered(project)) {
      return
    }
    event.preventDefault()
    intercept(project, () => {
      window.open(href, '_blank', 'noopener,noreferrer')
    })
  }

  /**
   * "Open Project": saves a ticked "Do not show again", closes the popup and runs the held action. The action is read
   * first (`close` drops it) and runs in the same click, with no await before it, so the new tab is not blocked.
   */
  function proceed (dontShowAgain = false): void {
    // A second click while the popup fades out must not save the dismissal again.
    if (!open.value) {
      return
    }
    const action = held
    close(dontShowAgain)
    action?.()
  }

  /**
   * The popup is closed (the X, Esc, a click outside). A ticked "Do not show again" is recorded on the panel for this
   * user and project.
   */
  function close (dontShowAgain: boolean): void {
    const left = target.value
    held = null
    open.value = false
    if (dontShowAgain && left) {
      void dismiss(left.instanceId)
    }
  }

  /** The popup has closed: its details (and the values they read) go. */
  function clear (): void {
    if (!open.value) {
      target.value = null
    }
  }

  async function dismiss (instanceId: number | string): Promise<void> {
    const key = String(instanceId)
    dismissed.add(key)
    try {
      await dismissAppCredentials(instanceId)
    } catch (error) {
      dismissed.delete(key)
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    }
  }

  return { open, target, showing, offered, intercept, openProject, interceptLink, proceed, close, clear }
})

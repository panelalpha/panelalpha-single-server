/** The element that has the focus now, or null when it is the page itself (`body`) or none. */
export function focusedElement (doc: Document = document): HTMLElement | null {
  const active = doc.activeElement
  return active instanceof HTMLElement && active !== doc.body && active !== doc.documentElement ? active : null
}

/**
 * Gives the focus back to the element that opened a dialog, once the dialog has left: only while it is still on the page and
 * the focus is on nothing (the closed dialog's content is gone) or still inside a dialog's overlay that is closing.
 */
export function focusBackAfterDialog (opener: HTMLElement | null, doc: Document = document): void {
  if (!opener || !opener.isConnected) {
    return
  }
  const now = focusedElement(doc)
  if (now !== null && now !== opener && !now.closest('.v-overlay')) {
    return
  }
  opener.focus({ preventScroll: true })
}

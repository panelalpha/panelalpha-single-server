import { afterEach, describe, expect, it } from 'vitest'
import { focusBackAfterDialog, focusedElement } from './dialog-focus'

// After a dialog closes, the focus must not stay on the body, where the next Tab starts from the top of the page.
describe('dialog focus', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  function button (label: string, parent: HTMLElement = document.body): HTMLButtonElement {
    const element = document.createElement('button')
    element.textContent = label
    parent.append(element)
    return element
  }

  it('names the focused element, never the body', () => {
    const share = button('Share')
    ;(document.activeElement as HTMLElement | null)?.blur()
    expect(focusedElement()).toBeNull()
    share.focus()
    expect(focusedElement()).toBe(share)
  })

  it('gives the focus back to the opener once the dialog has left', () => {
    const share = button('Share')
    share.blur()
    focusBackAfterDialog(share)
    expect(document.activeElement).toBe(share)
  })

  it('takes it back from a closing overlay too', () => {
    const share = button('Share')
    const overlay = document.createElement('div')
    overlay.className = 'v-overlay'
    document.body.append(overlay)
    button('Close', overlay).focus()
    focusBackAfterDialog(share)
    expect(document.activeElement).toBe(share)
  })

  it('leaves the focus where the page put it, and an opener that is gone', () => {
    const share = button('Share')
    const other = button('Search')
    other.focus()
    focusBackAfterDialog(share)
    expect(document.activeElement).toBe(other)

    share.remove()
    other.blur()
    focusBackAfterDialog(share)
    expect(document.activeElement).toBe(document.body)
    focusBackAfterDialog(null)
  })
})

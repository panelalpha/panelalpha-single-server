// The floating Add Project button of the mobile shell (at 375 px it can cover a project card's WP Admin button, the
// newest backup row and the first theme card). It hides while the page scrolls down and shows again on the way up or near the top;
// a move under the threshold (a bounce, a sub-pixel scroll) keeps the current state.

/** How far the page has to move before the button changes state. */
export const FAB_SCROLL_THRESHOLD = 8

/** Whether the button is hidden after the page scrolled from `from` to `to`. */
export function fabHiddenAfterScroll (from: number, to: number, hidden: boolean): boolean {
  if (to <= FAB_SCROLL_THRESHOLD) {
    return false
  }
  if (Math.abs(to - from) < FAB_SCROLL_THRESHOLD) {
    return hidden
  }
  return to > from
}

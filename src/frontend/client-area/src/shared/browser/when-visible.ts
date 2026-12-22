/**
 * Runs `callback` once, when the element is (nearly) on screen, or at once where the browser has no IntersectionObserver.
 * The returned function stops the watch: call it on unmount.
 */
export function whenVisible (element: Element, callback: () => void): () => void {
  if (typeof IntersectionObserver === 'undefined') {
    callback()
    return () => {}
  }
  const observer = new IntersectionObserver(entries => {
    if (entries.some(entry => entry.isIntersecting)) {
      observer.disconnect()
      callback()
    }
  }, { rootMargin: '100px' })
  observer.observe(element)
  return () => observer.disconnect()
}

// Rules of the permissions dialog and of the upload from a URL. The calls are in `file-manager.api.ts`.

const MODE_PATTERN = /^[0-7]{3,4}$/

/** The Engine takes 3 or 4 octal digits (`644`, `0755`). */
export function isValidMode (mode: string): boolean {
  return MODE_PATTERN.test(mode.trim())
}

/** Only `http` and `https` addresses can be fetched. */
export function isHttpUrl (value: string): boolean {
  try {
    const { protocol } = new URL(value.trim())
    return protocol === 'http:' || protocol === 'https:'
  } catch {
    return false
  }
}

/** The default file name of a fetch: the last segment of the URL path, or an empty text when there is none. */
export function filenameFromUrl (value: string): string {
  try {
    const segments = new URL(value.trim()).pathname.split('/').filter(segment => segment !== '')
    return decodeURIComponent(segments.at(-1) ?? '')
  } catch {
    return ''
  }
}

/** The longest search term the panel's list endpoints accept; a longer one makes the URL too long for the web server (414). */
export const SEARCH_TERM_MAX_LENGTH = 255

export function capSearchTerm (value: string | null): string {
  return (value ?? '').slice(0, SEARCH_TERM_MAX_LENGTH)
}

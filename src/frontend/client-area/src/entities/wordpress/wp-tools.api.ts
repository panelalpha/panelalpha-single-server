import { api } from '@/shared/api/client'
import { isApiError } from '@/shared/api/error-message'
import { languageFromOption, localeForWordpress } from './wp-languages'

// The WordPress tools of the Engine that the details and developer pages use (`/instances/{id}/wp/...`). The client rewrites `instances` to
// `projects`. Every answer is the Engine's `{ data: ... }`. Language and search and replace run WP-CLI and can take up to 50 s.

/**
 * `GET /instances/{id}/wp/options/WPLANG`: the code of the language list the site uses. WordPress has no `WPLANG` option on a site that never
 * changed its language, and WP-CLI then fails with a 422: that reads as English, like an empty value. Any other failure is thrown.
 */
export async function getSiteLanguage (instanceId: number | string): Promise<string> {
  try {
    const { data } = await api.get<{ data?: { value?: unknown } }>(`/instances/${instanceId}/wp/options/WPLANG`)
    const value = data.data?.value
    return languageFromOption(typeof value === 'string' ? value : '')
  } catch (error) {
    if (isApiError(error) && error.response?.status === 422) {
      return 'en'
    }
    throw error
  }
}

/** `PUT /instances/{id}/wp/language` with `{ language }`: installs the language pack when needed and activates it. */
export async function setSiteLanguage (instanceId: number | string, code: string): Promise<void> {
  await api.put(`/instances/${instanceId}/wp/language`, { language: localeForWordpress(code) })
}

export interface SearchReplaceResult {
  /** The number of replacements the run made (or would make, in a dry run); `null` when WP-CLI's text names no number. */
  count: number | null
  /** WP-CLI's own text, for a run whose number could not be read. */
  message: string
}

/** The number in WP-CLI's closing line: "Success: Made 12 replacements." or "Success: 12 replacements to be made." */
export function replacementCount (message: string): number | null {
  const match = /(\d+)\s+replacements?/i.exec(message)
  return match ? Number(match[1]) : null
}

/**
 * `POST /instances/{id}/wp/search-replace` with `{ search, replacement, args }`. The tool has no `tables` field: table names and flags go in
 * `args`. A dry run sends `['--dry-run']`.
 */
export async function runSearchReplace (
  instanceId: number | string,
  body: { search: string, replacement: string, dryRun: boolean },
): Promise<SearchReplaceResult> {
  const { data } = await api.post<{ data?: { message?: unknown } }>(`/instances/${instanceId}/wp/search-replace`, {
    search: body.search,
    replacement: body.replacement,
    args: body.dryRun ? ['--dry-run'] : [],
  })
  const message = typeof data.data?.message === 'string' ? data.data.message : ''
  return { count: replacementCount(message), message }
}

/**
 * `POST /instances/{id}/wp/database/export` with `{ file }`: `wp db export` into `file` (home-relative, mode 0600). Runs WP-CLI, so it can
 * take up to 50 s.
 */
export async function exportDatabase (instanceId: number | string, file: string): Promise<void> {
  await api.post(`/instances/${instanceId}/wp/database/export`, { file })
}

/**
 * The database the SQL import writes to: `wp db import` uses wp-config `DB_NAME`, whatever other databases the project has. Read from
 * `GET /instances/{id}/installation-details` (`data.database_name`); null when the answer has no name. A failed request is thrown.
 */
export async function getWordPressDatabaseName (instanceId: number | string): Promise<string | null> {
  const { data } = await api.get<{ data?: { database_name?: unknown } | null }>(`/instances/${instanceId}/installation-details`)
  const name = data.data?.database_name
  return typeof name === 'string' && name !== '' ? name : null
}

/** `POST /instances/{id}/wp/database/import` with `{ file }`: `wp db import` of a SQL file inside the project home. Up to 50 s. */
export async function importDatabase (instanceId: number | string, file: string): Promise<void> {
  await api.post(`/instances/${instanceId}/wp/database/import`, { file })
}

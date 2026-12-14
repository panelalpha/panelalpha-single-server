import { parseWordPressDate } from '@/shared/time/format-date'
import { fromNow } from '@/shared/time/from-now'

// The text of the Created column of the application passwords dialog.

/**
 * WP-CLI answers `created` as a Unix timestamp (seconds). A WordPress date text is read as UTC; anything else gives an empty text, so the
 * column is blank and not wrong.
 */
export function appPasswordCreatedText (value: unknown, now: Date = new Date()): string {
  if (typeof value === 'number' && Number.isFinite(value)) {
    return fromNow(new Date(value * 1000), now)
  }
  if (typeof value === 'string' && value.trim() !== '') {
    const date = /^\d+$/.test(value.trim()) ? new Date(Number(value) * 1000) : parseWordPressDate(value)
    return Number.isNaN(date.getTime()) ? '' : fromNow(date, now)
  }
  return ''
}

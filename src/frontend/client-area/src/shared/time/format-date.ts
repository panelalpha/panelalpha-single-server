// Date parsing that stands in for `moment(value)` (no `moment` dependency). Display goes through `date-format.ts`.

// `moment('YYYY-MM-DD[ T]HH:mm[:ss]')` is local time (the API sends zone-less strings); `new Date()` parses
// the date-only form as UTC and the space form implementation-dependently, so those are built from parts.
// An ISO string with a zone (`...Z`) does not match and goes through `new Date`, as moment does.
const LOCAL_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/

export function parseDate (value: string | number | Date): Date {
  if (typeof value === 'string') {
    const match = LOCAL_DATE_RE.exec(value.trim())
    if (match) {
      const [, year, month, day, hour, minute, second] = match
      return new Date(
        Number(year),
        Number(month) - 1,
        Number(day),
        Number(hour ?? 0),
        Number(minute ?? 0),
        Number(second ?? 0),
      )
    }
  }
  return new Date(value)
}

// WordPress stores its own timestamps (the `wp ... list --format=json` dates such as `user_registered`) in UTC
// without a zone, so `parseDate` would read them as local time. Those are built from parts in UTC; a value that
// carries a zone does not match and goes through `new Date`.
const WORDPRESS_DATE_RE = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?$/

/** A WordPress timestamp of the shape `YYYY-MM-DD HH:mm:ss`, read as the UTC instant it is. */
export function parseWordPressDate (value: string): Date {
  const match = WORDPRESS_DATE_RE.exec(value.trim())
  if (!match) {
    return new Date(value)
  }
  const [, year, month, day, hour, minute, second] = match
  return new Date(Date.UTC(
    Number(year),
    Number(month) - 1,
    Number(day),
    Number(hour),
    Number(minute),
    Number(second ?? 0),
  ))
}

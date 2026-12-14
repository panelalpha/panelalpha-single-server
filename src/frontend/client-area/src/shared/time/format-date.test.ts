import { describe, expect, it } from 'vitest'
import { parseDate, parseWordPressDate } from './format-date'

describe('format-date', () => {
  it('reads a zone-less string as local time', () => {
    expect(parseDate('2026-10-05 09:07:33').getTime()).toBe(new Date(2026, 9, 5, 9, 7, 33).getTime())
    expect(parseDate('2026-10-05T23:59').getTime()).toBe(new Date(2026, 9, 5, 23, 59).getTime())
  })

  it('reads the date-only form as local midnight, not UTC', () => {
    expect(parseDate('2026-10-05').getTime()).toBe(new Date(2026, 9, 5).getTime())
  })

  it('reads an ISO string with a zone as that instant', () => {
    expect(parseDate('2026-10-05T12:00:00.000Z').toISOString()).toBe('2026-10-05T12:00:00.000Z')
  })

  it('answers an invalid date for an unparsable value', () => {
    expect(Number.isNaN(parseDate('not a date').getTime())).toBe(true)
  })

  it('parseDate passes a Date through', () => {
    const date = new Date(2026, 9, 5)
    expect(parseDate(date).getTime()).toBe(date.getTime())
  })

  it('parseWordPressDate reads the zone-less WordPress timestamp as UTC', () => {
    expect(parseWordPressDate('2026-11-14 20:40:32').toISOString()).toBe('2026-11-14T20:40:32.000Z')
    expect(parseWordPressDate('2026-11-14T20:40').toISOString()).toBe('2026-11-14T20:40:00.000Z')
  })

  it('parseWordPressDate leaves a timestamp that carries a zone to Date', () => {
    expect(parseWordPressDate('2026-11-14T20:40:32Z').toISOString()).toBe('2026-11-14T20:40:32.000Z')
    expect(parseWordPressDate('2026-11-14T21:40:32+01:00').toISOString()).toBe('2026-11-14T20:40:32.000Z')
  })
})

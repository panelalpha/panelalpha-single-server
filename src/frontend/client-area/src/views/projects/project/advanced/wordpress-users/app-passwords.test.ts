import { describe, expect, it } from 'vitest'
import { appPasswordCreatedText } from './app-passwords'

const NOW = new Date('2026-12-07T12:00:00Z')

describe('appPasswordCreatedText', () => {
  it('reads a number as Unix seconds', () => {
    const twoHoursAgo = NOW.getTime() / 1000 - 2 * 3600
    expect(appPasswordCreatedText(twoHoursAgo, NOW)).toBe('2 hours ago')
  })

  it('reads a numeric text as Unix seconds', () => {
    const threeDaysAgo = NOW.getTime() / 1000 - 3 * 86_400
    expect(appPasswordCreatedText(String(threeDaysAgo), NOW)).toBe('3 days ago')
  })

  it('reads a WordPress date text as UTC', () => {
    expect(appPasswordCreatedText('2026-12-07 10:00:00', NOW)).toBe('2 hours ago')
  })

  it('gives an empty text for a missing or unreadable value', () => {
    expect(appPasswordCreatedText(null, NOW)).toBe('')
    expect(appPasswordCreatedText('', NOW)).toBe('')
    expect(appPasswordCreatedText(Number.NaN, NOW)).toBe('')
  })
})

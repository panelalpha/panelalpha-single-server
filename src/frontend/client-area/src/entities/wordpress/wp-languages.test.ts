import { describe, expect, it } from 'vitest'
import { languageFromOption, localeForWordpress, WP_LANGUAGES } from './wp-languages'

describe('WP_LANGUAGES', () => {
  it('keeps the 37 codes of the onboarding form in legacy order', () => {
    expect(WP_LANGUAGES).toHaveLength(37)
    expect(WP_LANGUAGES[0]).toBe('en')
    expect(WP_LANGUAGES.at(-1)).toBe('zh_HK')
  })
})

describe('localeForWordpress', () => {
  it('sends English as en_US and every other code as it is', () => {
    expect(localeForWordpress('en')).toBe('en_US')
    expect(localeForWordpress('pl_PL')).toBe('pl_PL')
    expect(localeForWordpress('ar')).toBe('ar')
  })
})

describe('languageFromOption', () => {
  it('reads an empty value and en_US as English', () => {
    expect(languageFromOption('')).toBe('en')
    expect(languageFromOption('  ')).toBe('en')
    expect(languageFromOption(null)).toBe('en')
    expect(languageFromOption(undefined)).toBe('en')
    expect(languageFromOption('en_US')).toBe('en')
  })

  it('keeps any other locale, also one the list does not have', () => {
    expect(languageFromOption('pl_PL')).toBe('pl_PL')
    expect(languageFromOption('de_DE_formal')).toBe('de_DE_formal')
  })
})

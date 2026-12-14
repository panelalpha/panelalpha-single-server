import { describe, expect, it } from 'vitest'
import { SETTINGS_TABS, tabIndex, tabQuery, visibleTabs } from './settings-tabs'

describe('settings-tabs', () => {
  it('lists General, Backups and AI Console: the backup key is a row of Backups, the API keys are My Account\'s', () => {
    expect(SETTINGS_TABS).toEqual(['general', 'backups', 'ai-console'])
  })

  it('shows AI Console only where its model may be set here', () => {
    expect(visibleTabs(false)).toEqual(['general', 'backups'])
    expect(visibleTabs(true)).toEqual(['general', 'backups', 'ai-console'])
  })

  it('tabIndex opens General for a missing or unknown tab', () => {
    expect(tabIndex(undefined)).toBe(0)
    expect(tabIndex('general')).toBe(0)
    expect(tabIndex('nope')).toBe(0)
  })

  it('tabIndex opens Backups for ?tab=backups', () => {
    expect(tabIndex('backups')).toBe(1)
    expect(tabIndex(['backups'])).toBe(1)
  })

  it('tabIndex opens General for ?tab=api and ?tab=backup-key, which are no Settings tabs any more', () => {
    expect(tabIndex('api')).toBe(0)
    expect(tabIndex('backup-key')).toBe(0)
  })

  it('tabIndex opens AI Console only when it is shown', () => {
    expect(tabIndex('ai-console')).toBe(0)
    expect(tabIndex('ai-console', visibleTabs(true))).toBe(2)
  })

  it('tabQuery returns null when the URL already says so', () => {
    expect(tabQuery(0, {})).toBeNull()
    expect(tabQuery(0, { state: 'abc' })).toBeNull()
  })

  it('tabQuery puts Backups into the URL and keeps the rest of the query', () => {
    expect(tabQuery(1, {})).toEqual({ tab: 'backups' })
    expect(tabQuery(1, { state: 'abc' })).toEqual({ state: 'abc', tab: 'backups' })
    expect(tabQuery(1, { tab: 'backups' })).toBeNull()
  })

  it('tabQuery puts AI Console into the URL', () => {
    expect(tabQuery(2, {}, visibleTabs(true))).toEqual({ tab: 'ai-console' })
    expect(tabQuery(2, { tab: 'ai-console' }, visibleTabs(true))).toBeNull()
  })

  it('tabQuery drops the tab for General and keeps state and result', () => {
    expect(tabQuery(0, { tab: 'backups', state: 'abc', result: 'ok' })).toEqual({ state: 'abc', result: 'ok' })
  })
})

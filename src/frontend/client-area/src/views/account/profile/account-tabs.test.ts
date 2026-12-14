import { describe, expect, it } from 'vitest'
import { accountTabIndex, accountTabQuery, accountTabs } from './account-tabs'

describe('the tabs of My Account', () => {
  it('has the API tab third, only where /home offers it', () => {
    expect(accountTabs(true)).toEqual(['user', 'devices', 'api'])
    expect(accountTabs(false)).toEqual(['user', 'devices'])
  })

  it('opens the tab ?tab= names when the page has it, else Personal Information', () => {
    expect(accountTabIndex('api', accountTabs(true))).toBe(2)
    expect(accountTabIndex(['devices'], accountTabs(true))).toBe(1)
    expect(accountTabIndex('api', accountTabs(false))).toBe(0)
    expect(accountTabIndex(undefined, accountTabs(true))).toBe(0)
    expect(accountTabIndex('nope', accountTabs(true))).toBe(0)
  })

  it('puts the open tab into the query, Personal Information as no tab, and keeps the rest', () => {
    const tabs = accountTabs(true)
    expect(accountTabQuery(2, { change_password_required: 'true' }, tabs)).toEqual({ change_password_required: 'true', tab: 'api' })
    expect(accountTabQuery(0, { tab: 'devices', x: '1' }, tabs)).toEqual({ x: '1' })
    expect(accountTabQuery(2, { tab: 'api', tokens: 'rest' }, tabs)).toBeNull()
    expect(accountTabQuery(0, {}, tabs)).toBeNull()
  })

  it('drops the API tab\'s token list when another tab opens', () => {
    const tabs = accountTabs(true)
    expect(accountTabQuery(1, { tab: 'api', tokens: 'rest' }, tabs)).toEqual({ tab: 'devices' })
    expect(accountTabQuery(0, { tab: 'api', tokens: 'activity' }, tabs)).toEqual({})
  })
})

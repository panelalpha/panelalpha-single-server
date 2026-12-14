import { describe, expect, it } from 'vitest'
import { queryWithTab, tabFromQuery } from './ai-console-tabs'

describe('ai-console-tabs', () => {
  it('reads the open tab from the query; a new chat and an unknown tab are Chat', () => {
    expect(tabFromQuery({ tab: 'permissions' }, true)).toBe('permissions')
    expect(tabFromQuery({ tab: 'activity' }, true)).toBe('activity')
    expect(tabFromQuery({ tab: 'files' }, true)).toBe('files')
    expect(tabFromQuery({ tab: ['permissions', 'chat'] }, true)).toBe('permissions')
    expect(tabFromQuery({}, true)).toBe('chat')
    expect(tabFromQuery({ tab: 'nope' }, true)).toBe('chat')
    expect(tabFromQuery({ tab: 'permissions' }, false)).toBe('chat')
  })

  it('writes the tab into the query, Chat by leaving it out', () => {
    expect(queryWithTab({ x: '1' }, 'permissions')).toEqual({ x: '1', tab: 'permissions' })
    expect(queryWithTab({ x: '1', tab: 'permissions' }, 'chat')).toEqual({ x: '1' })
  })
})

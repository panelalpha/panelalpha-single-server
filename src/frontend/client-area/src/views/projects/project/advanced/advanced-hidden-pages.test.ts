import { describe, expect, it } from 'vitest'
import { ADVANCED_HIDDEN_PAGES, hiddenAdvancedPageOf, isAdvancedPageHidden } from './advanced-hidden-pages'

describe('advanced hidden pages', () => {
  // Neither Users nor Copy Project is hidden: the app Users page follows the app (the sidebar), Copy Project the plan flag and the privilege.
  it('hides no page', () => {
    expect(ADVANCED_HIDDEN_PAGES).toEqual([])
    expect(isAdvancedPageHidden('users')).toBe(false)
    expect(isAdvancedPageHidden('copy-instance')).toBe(false)
    expect(isAdvancedPageHidden('wordpress-users')).toBe(false)
    expect(isAdvancedPageHidden('details')).toBe(false)
  })

  it.each([
    ['/projects/5/advanced/users', null],
    ['/instances/5/advanced/users', null],
    ['/projects/5/advanced/copy-instance', null],
    ['/instances/5/advanced/copy-instance/', null],
    ['/instances/5/advanced/wordpress-users', null],
    ['/projects/5/advanced/details', null],
    ['/projects/5/users', null],
    [undefined, null],
  ])('hiddenAdvancedPageOf(%s) is %s', (path, expected) => {
    expect(hiddenAdvancedPageOf(path)).toBe(expected)
  })
})

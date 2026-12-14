import { describe, expect, it } from 'vitest'
import { activeGroupBase, normalizePickedHex, PREDEFINED_COLOR_GROUPS } from './color-groups'

describe('activeGroupBase', () => {
  it('returns the base of the group whose every key matches', () => {
    expect(activeGroupBase({ ...PREDEFINED_COLOR_GROUPS[2] })).toBe('#448ED6')
  })

  it('ignores letter case', () => {
    const lower = Object.fromEntries(Object.entries(PREDEFINED_COLOR_GROUPS[0]).map(([k, v]) => [k, v.toLowerCase()]))
    expect(activeGroupBase(lower)).toBe('#07C07E')
  })

  it('returns an empty string for a partial match (only the base equals)', () => {
    expect(activeGroupBase({ ...PREDEFINED_COLOR_GROUPS[0], darken1: '#000000' })).toBe('')
  })

  it('returns an empty string when no group matches or the colours are empty', () => {
    expect(activeGroupBase({ base: '#123456', lighten1: '#123456', lighten2: '#123456', lighten4: '#123456', darken1: '#123456' })).toBe('')
    expect(activeGroupBase({})).toBe('')
  })

  it('matches on the keys present in the selection only, as legacy', () => {
    expect(activeGroupBase({ base: '#EF9840', darken1: '#E3903C' })).toBe('#EF9840')
  })
})

describe('PREDEFINED_COLOR_GROUPS', () => {
  const channels = (hex: string) => [1, 3, 5].map(at => Number.parseInt(hex.slice(at, at + 2), 16))

  it('gives every group a lighten1 lighter than its base on every channel (pitest16-44)', () => {
    for (const group of PREDEFINED_COLOR_GROUPS) {
      const base = channels(group.base)
      const lighter = channels(group.lighten1).map((value, index) => value > base[index]!)
      expect({ base: group.base, lighter }).toEqual({ base: group.base, lighter: [true, true, true] })
    }
  })

  it('still marks the group of a theme saved with the old lighten1', () => {
    expect(activeGroupBase({ base: '#9D5EAD', lighten1: '#9D5EAD', lighten2: '#EDD2F4', lighten4: '#F6EAF9', darken1: '#854495' })).toBe('#9D5EAD')
    expect(activeGroupBase({ base: '#44aa92', lighten1: '#345567', lighten2: '#CFF0E8', lighten4: '#E5F8F3', darken1: '#30927A' })).toBe('#44AA92')
    // The old value of one group is no match for another.
    expect(activeGroupBase({ ...PREDEFINED_COLOR_GROUPS[0], lighten1: '#345567' })).toBe('')
  })
})

describe('normalizePickedHex', () => {
  it('keeps 6 digits upper-case like V2 color.hex and drops alpha', () => {
    expect(normalizePickedHex('#1fd895')).toBe('#1FD895')
    expect(normalizePickedHex('#1fd895ff')).toBe('#1FD895')
  })

  it('passes anything else through', () => {
    expect(normalizePickedHex('rgb(1 2 3)')).toBe('rgb(1 2 3)')
  })
})

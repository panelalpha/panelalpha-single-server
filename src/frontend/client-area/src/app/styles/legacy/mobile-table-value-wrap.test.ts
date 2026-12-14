// @vitest-environment node
import { resolve } from 'node:path'
import { compile } from 'sass-embedded'
import { describe, expect, it } from 'vitest'

// A mobile table card is a table cell, which grows to its longest word: a long value without spaces (an FTP user name)
// made the card wider than the phone.
const css = compile(resolve(__dirname, '_mobileTableItems.scss')).css

describe('mobile table card values', () => {
  it('breaks a long value without spaces inside the card', () => {
    expect(css).toMatch(/\.mobile-table-item__value \{\s*overflow-wrap: anywhere;\s*\}/)
  })
})

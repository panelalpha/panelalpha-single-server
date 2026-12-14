// The Table view's header (`InstanceTableCustomSort`) is one row of columns at every width. The project rows and their staging rows
// stacked their cells in one column below xl (`flex-column flex-xl-row`), so from a phone up to 1919 px every value sat under no
// header and the table scrolled sideways into empty columns. A row is a row at every width, like its header.
// jsdom applies no breakpoint classes, so this guard reads the template.
// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const template = readFileSync(resolve(__dirname, 'InstanceTable.vue'), 'utf8')

/**
 * The static `class` of the `<div>` that carries `data-testid="<testid>"`, wherever the attributes sit in the tag (a
 * `v-for` or `:key` may come first; a bound `:class` is not it).
 */
function classOf (testid: string): string {
  const tag = [...template.matchAll(/<div\b(?:[^>"]|"[^"]*")*>/g)]
    .map(match => match[0])
    .find(opening => opening.includes(`data-testid="${testid}"`)) ?? ''
  return /\sclass="([^"]*)"/.exec(tag)?.[1] ?? ''
}

describe('InstanceTable: a row has the header\'s columns at every width', () => {
  it('lays a project row out as a row, not a column below a breakpoint', () => {
    const classes = classOf('instance-table-row').split(/\s+/)
    expect(classes).toContain('table-row')
    expect(classes).toContain('flex-row')
    expect(classes).not.toContain('flex-column')
  })

  it('lays a staging row out as a row, not a column below a breakpoint', () => {
    const classes = classOf('instance-table-subrow').split(/\s+/)
    expect(classes).toContain('table-subrow')
    expect(classes).toContain('flex-row')
    expect(classes).not.toContain('flex-column')
  })
})

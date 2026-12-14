import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import ShareAccessTable from './ShareAccessTable.vue'

describe('ShareAccessTable card', () => {
  it('puts share-access-table on the card root of the DataTable', async () => {
    const wrapper = await mountKit(ShareAccessTable, {
      props: {
        rows: [{ key: 'owner:jane@example.com', owner: true, name: 'Jane', email: 'jane@example.com' }],
        roles: [],
      },
    })
    expect(wrapper.find('.data-table').classes()).toContain('share-access-table')
  })
})

// jsdom does not evaluate scoped SCSS, so the rule that beats the dialog shadow is pinned in the source.
describe('ShareAccessTable style', () => {
  const style = readFileSync(join(import.meta.dirname, 'ShareAccessTable.vue'), 'utf8').split('<style', 2)[1]!

  it('uses a selector of at least four classes, so it beats the dialog rule (0,4,0)', () => {
    expect(style).toMatch(/(?:\.share-access-table){4,}\s*\{/)
  })

  it('removes the shadow and draws the legacy 1px border from the theme', () => {
    const rule = style.match(/(?:\.share-access-table){4,}\s*\{([^}]*)\}/)?.[1] ?? ''
    expect(rule).toContain('box-shadow: none !important;')
    expect(rule).toContain('border: 1px solid var(--v-gray-lighten3);')
  })
})

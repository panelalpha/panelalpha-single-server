import { afterEach, describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import TablePreviewShell from './TablePreviewShell.vue'

const width = window.innerWidth

const HEADERS = [
  { text: 'name', label: 'Name', value: 'name', sortable: false },
  { text: 'size', label: 'Size', value: 'size', sortable: false },
  { text: '', label: '', value: 'actions', sortable: false },
]

describe('TablePreviewShell', () => {
  afterEach(() => {
    window.innerWidth = width
  })

  it('shows the headers, 8 rows of grey bars and the slot content in the card', async () => {
    window.innerWidth = 1600
    const wrapper = await mountKit(TablePreviewShell, {
      props: { headers: HEADERS },
      slots: { default: '<p data-testid="overlay-text">Nothing here</p>' },
    })

    expect(wrapper.findAll('.custom-sort__item').map(cell => cell.text())).toEqual(['Name', 'Size'])
    const rows = wrapper.findAll('tr').filter(row => row.find('.table-preview__bone').exists())
    expect(rows).toHaveLength(8)
    for (const row of rows) {
      expect(row.findAll('td')).toHaveLength(HEADERS.length)
      expect(row.findAll('.table-preview__bone')).toHaveLength(HEADERS.length)
    }
    expect(wrapper.get('.table-preview__card [data-testid="overlay-text"]').text()).toBe('Nothing here')
  })

  it('keeps the table out of the tab order and the reading order', async () => {
    const wrapper = await mountKit(TablePreviewShell, { props: { headers: HEADERS } })

    const table = wrapper.get('.table-preview__table')
    expect(table.attributes('inert')).toBeDefined()
    expect(table.attributes('aria-hidden')).toBe('true')
  })

  it('adds the class of a column to its bars only', async () => {
    const wrapper = await mountKit(TablePreviewShell, { props: { headers: HEADERS, boneClasses: { name: 'wide' } } })

    const firstRow = wrapper.findAll('tr').find(row => row.find('.table-preview__bone').exists())!
    const bones = firstRow.findAll('.table-preview__bone')
    expect(bones[0]!.classes()).toContain('wide')
    expect(bones[1]!.classes()).not.toContain('wide')
  })

  it('passes attributes such as data-testid to its root', async () => {
    const wrapper = await mountKit(TablePreviewShell, { props: { headers: HEADERS }, attrs: { 'data-testid': 'preview' } })

    expect(wrapper.get('[data-testid="preview"]').classes()).toContain('table-preview')
  })
})

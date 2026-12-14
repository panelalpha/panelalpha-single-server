import type { InstanceKey } from './instance-keys'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import InstanceTableCustomSort from './InstanceTableCustomSort.vue'

// The header of the projects list view. Every column it draws takes the width its cells take, so a column the list hides must
// leave no column behind here either (a Visitors column hidden in the rows but kept in the header moves every cell after
// Status one column left).

function keys (visitorsShown: boolean): InstanceKey[] {
  return [
    { text: '', value: 'select', sortable: false },
    { text: 'name', value: 'name', sortable: true, customClass: 'title' },
    { text: 'status', value: 'subInstances[0].status.value', sortable: false },
    { text: 'visitors', value: 'visitors', sortable: false, isShowed: visitorsShown },
    { text: 'bandwidth', value: 'bandwidth', sortable: true },
    { text: 'shares', value: 'shares', sortable: false },
    { text: 'collaborate', value: 'collaborate', sortable: false, isShowed: false },
    { text: 'newest', value: 'created_at', sortable: true },
    { text: 'actions', value: 'actions', sortable: false },
  ]
}

describe('InstanceTableCustomSort', () => {
  it('draws a column for every header it shows', async () => {
    const wrapper = await mountKit(InstanceTableCustomSort, { props: { headers: keys(true) } })

    expect(wrapper.findAll('.sort-item')).toHaveLength(8)
    expect(wrapper.findAll('.sort-item')[3]!.classes()).toContain('item--visitors')
    wrapper.unmount()
  })

  it('draws no column for a header the list hides, so the cells after it stay under theirs', async () => {
    const wrapper = await mountKit(InstanceTableCustomSort, { props: { headers: keys(false) } })

    const cells = wrapper.findAll('.sort-item')
    // Visitors is gone; the empty collaborate column was already hidden.
    expect(cells).toHaveLength(7)
    expect(wrapper.find('.item--visitors').exists()).toBe(false)
    expect(cells.map(cell => cell.text()).filter(Boolean)).toEqual([
      'table.header.name',
      'table.header.status',
      'table.header.bandwidth',
      'table.header.shares',
      'table.header.newest',
      'table.header.actions',
    ])
    wrapper.unmount()
  })

  it('keeps the select-all checkbox in the first column it draws', async () => {
    const wrapper = await mountKit(InstanceTableCustomSort, { props: { headers: keys(false) } })

    expect(wrapper.findAll('.sort-item')[0]!.classes()).toContain('item--select')
    expect(wrapper.findAll('.sort-item')[0]!.find('.custom-sort__checkbox').exists()).toBe(true)
    expect(wrapper.findAll('.custom-sort__checkbox')).toHaveLength(1)
    wrapper.unmount()
  })
})

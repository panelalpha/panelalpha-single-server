import type { InstanceResource } from '@/entities/project/instance-resource'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import UsageItem from './UsageItem.vue'

function item (bandwidth: string, storage: string, busy = false): InstanceResource {
  return {
    hasActionInProgress: () => busy,
    info: {
      bandwidth: { current: bandwidth, max: '10 GB' },
      storage: { current: storage, max: '5 GB' },
    },
  } as unknown as InstanceResource
}

describe('UsageItem', () => {
  it.each([
    ['bandwidth', '1.2 GB', '1.2 GB / 10 GB'],
    ['storage', '300 MB', '300 MB / 5 GB'],
  ] as const)('shows the %s figures under its column class', async (metric, current, title) => {
    const wrapper = await mountKit(UsageItem, { props: { item: item('1.2 GB', '300 MB'), metric, main: true } })
    expect(wrapper.classes()).toEqual(['table-item', `item--${metric}`, 'group-start'])
    expect(wrapper.get('.item__value--usage').attributes('title')).toBe(title)
    expect(wrapper.get('.item__value-current').text()).toBe(current)
    wrapper.unmount()
  })

  it('shows no data for an empty figure and for a row that is not the main one', async () => {
    const empty = await mountKit(UsageItem, { props: { item: item('0 B', '0 B'), metric: 'storage', main: true } })
    expect(empty.text()).toBe('general.nodata')
    empty.unmount()

    const sub = await mountKit(UsageItem, { props: { item: item('1.2 GB', '300 MB'), metric: 'bandwidth' } })
    expect(sub.classes()).toEqual(['table-item', 'item--bandwidth'])
    expect(sub.text()).toBe('general.nodata')
    sub.unmount()
  })
})

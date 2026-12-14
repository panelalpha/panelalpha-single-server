import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import TimePicker from './TimePicker.vue'

// t(key) answers the key in the kit, so a label reads `4:42 general.am`.
async function items (props: Record<string, unknown>): Promise<string[]> {
  const wrapper = await mountKit(TimePicker, { props })
  const list = wrapper.findComponent({ name: 'VAutocomplete' }).props('items') as string[]
  wrapper.unmount()
  return list
}

describe('TimePicker', () => {
  it('offers the quarter-hour grid when the project has no minute of its own', async () => {
    const options = await items({ modelValue: '4:00 AM' })
    expect(options).toHaveLength(96)
    expect(options).not.toContain('4:42 general.am')
  })

  it('keeps the project\'s own minute in the list, so a saved schedule can be picked again', async () => {
    const options = await items({ modelValue: '4:42 AM', keep: '4:42 AM' })
    expect(options).toContain('4:42 general.am')
    expect(options.indexOf('4:42 general.am')).toBe(options.indexOf('4:30 general.am') + 1)
  })

  it('shows each time once in a row of the open list', async () => {
    // The item slot prints the label itself; the list item must not print it a second time (base#411 note 616780).
    const host = document.createElement('div')
    document.body.append(host)
    const wrapper = await mountKit(TimePicker, { props: { modelValue: '4:00 AM' }, attrs: { menu: true }, attachTo: host })
    await flushPromises()

    const rows = [...document.body.querySelectorAll<HTMLElement>('.v-autocomplete__content .v-list-item')]
    expect(rows.length).toBeGreaterThan(0)
    expect(rows[0]?.textContent?.trim()).toBe('12:00 general.am')
    for (const row of rows) {
      expect(row.querySelector('.v-list-item-title')).toBeNull()
    }

    wrapper.unmount()
    host.remove()
  })
})

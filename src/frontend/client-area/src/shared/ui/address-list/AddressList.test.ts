import { describe, expect, it } from 'vitest'
import { h } from 'vue'
import { mountKit } from '@/test/mount-kit'
import AddressList from './AddressList.vue'

describe('AddressList', () => {
  it('renders a list with its slot and passes attrs to the list', async () => {
    const wrapper = await mountKit(AddressList, {
      attrs: { 'data-testid': 'list' },
      slots: { default: () => h('li', 'row') },
    })
    expect(wrapper.element.tagName).toBe('UL')
    expect(wrapper.classes()).toContain('address-list')
    expect(wrapper.attributes('data-testid')).toBe('list')
    expect(wrapper.get('li').text()).toBe('row')
    wrapper.unmount()
  })
})

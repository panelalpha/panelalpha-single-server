import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import NoDataTableUsers from './NoDataTableUsers.vue'

describe('NoDataTableUsers', () => {
  it('renders the 64x64 svg painted with the illustration theme variables', async () => {
    const wrapper = await mountKit(NoDataTableUsers)
    expect(wrapper.element.tagName.toLowerCase()).toBe('svg')
    expect(wrapper.attributes('width')).toBe('64')
    expect(wrapper.attributes('height')).toBe('64')
    expect(wrapper.attributes('viewBox')).toBe('0 0 64 64')
    expect(wrapper.html()).not.toContain('#')
    expect(wrapper.html()).toContain('var(--v-illustrations-lighten2)')
    expect(wrapper.html()).toContain('var(--v-illustrations-darken1)')
    wrapper.unmount()
  })
})

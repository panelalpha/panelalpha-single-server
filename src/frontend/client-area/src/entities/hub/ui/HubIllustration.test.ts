import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import HubIllustration from './HubIllustration.vue'

describe('HubIllustration', () => {
  it('renders an svg picture with a label, painted with the Hub illustration tokens', async () => {
    const wrapper = await mountKit(HubIllustration, { props: { label: 'Hub picture' } })
    expect(wrapper.element.tagName.toLowerCase()).toBe('svg')
    expect(wrapper.attributes('viewBox')).toBe('0 0 520 320')
    expect(wrapper.attributes('role')).toBe('img')
    expect(wrapper.attributes('aria-label')).toBe('Hub picture')
    expect(wrapper.html()).toContain('var(--v-hub-illustration-outline)')
    expect(wrapper.html()).toContain('var(--v-hub-illustration-accent)')
    expect(wrapper.html()).not.toMatch(/#[0-9a-f]{3,8}\b/i)
    wrapper.unmount()
  })
})

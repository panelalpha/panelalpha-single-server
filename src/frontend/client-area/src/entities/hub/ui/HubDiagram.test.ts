import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import HubDiagram from './HubDiagram.vue'

describe('HubDiagram', () => {
  it('has the default test id, no ok class and an svg instead of an image', async () => {
    const wrapper = await mountKit(HubDiagram, { props: { alt: 'Alt text' } })
    expect(wrapper.attributes('data-testid')).toBe('hub-diagram')
    expect(wrapper.classes()).toContain('hub-diagram')
    expect(wrapper.classes()).not.toContain('hub-diagram--ok')
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.get('svg').attributes('aria-label')).toBe('Alt text')
    wrapper.unmount()
  })

  it('uses a custom test id and the ok class', async () => {
    const wrapper = await mountKit(HubDiagram, { props: { alt: 'Alt text', testid: 'custom-diagram', ok: true } })
    expect(wrapper.attributes('data-testid')).toBe('custom-diagram')
    expect(wrapper.classes()).toContain('hub-diagram--ok')
    wrapper.unmount()
  })
})

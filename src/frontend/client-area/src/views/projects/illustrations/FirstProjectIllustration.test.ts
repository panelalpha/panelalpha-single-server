import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import FirstProjectIllustration from './FirstProjectIllustration.vue'

describe('FirstProjectIllustration', () => {
  it('renders the layers inside an aria-hidden root', async () => {
    const wrapper = await mountKit(FirstProjectIllustration)
    expect(wrapper.classes()).toContain('first-project-illustration')
    expect(wrapper.attributes('aria-hidden')).toBe('true')
    expect(wrapper.findAll('svg.first-project-illustration__layer')).toHaveLength(3)
    expect(wrapper.text()).toContain('Deploy')
    wrapper.unmount()
  })

  it('paints with theme classes only: no hex colour and no inline style', async () => {
    const wrapper = await mountKit(FirstProjectIllustration)
    const html = wrapper.html()
    expect(html).not.toMatch(/#[0-9a-f]{3,8}\b/i)
    expect(html).not.toContain('style=')
    expect(html).toContain('fp-fill-docker')
    wrapper.unmount()
  })
})

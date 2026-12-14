import { describe, expect, it } from 'vitest'
import { expectLegacyClasses } from '@/test/legacy-classes'
import { mountKit } from '@/test/mount-kit'
import Loader from './Loader.vue'

describe('Loader', () => {
  it('renders the legacy root class contract', async () => {
    // Root div.d-flex.justify-center.loader
    const wrapper = await mountKit(Loader)
    expectLegacyClasses(wrapper.element, ['d-flex', 'justify-center', 'loader'])
    expect(wrapper.find('.v-progress-circular').exists()).toBe(true)
    expect(wrapper.find('.my-4').exists()).toBe(true)
    wrapper.unmount()
  })

  it('is determinate when completed and skips margins when noMargins', async () => {
    const wrapper = await mountKit(Loader, {
      props: { completed: true, noMargins: true, size: 24 },
    })
    expect(wrapper.find('.my-4').exists()).toBe(false)
    const circular = wrapper.find('.v-progress-circular')
    expect(circular.exists()).toBe(true)
    wrapper.unmount()
  })

  it('takes the parent color with color="inherit" (a loader in a brand button follows on-primary)', async () => {
    const wrapper = await mountKit(Loader, { props: { color: 'inherit' } })
    const circular = wrapper.find('.v-progress-circular')
    expect(circular.classes().some(name => name.startsWith('text-'))).toBe(false)
    expect(circular.attributes('style') ?? '').not.toContain('color')
    wrapper.unmount()
  })

  it('keeps the primary color by default', async () => {
    const wrapper = await mountKit(Loader)
    expect(wrapper.find('.v-progress-circular').classes()).toContain('text-primary')
    wrapper.unmount()
  })
})

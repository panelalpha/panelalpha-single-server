import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import ProBadge from './ProBadge.vue'

describe('ProBadge', () => {
  it('shows Pro by default, with the test id and a hidden lock', async () => {
    const wrapper = await mountKit(ProBadge)
    const badge = wrapper.get('[data-testid="pro-badge"]')
    expect(badge.text()).toBe('Pro')
    expect(badge.get('svg').attributes('aria-hidden')).toBe('true')
    expect(badge.classes()).toContain('pro-badge--pro')
    expect(badge.classes()).not.toContain('pro-badge--business')
  })

  it('shows Business for the business plan', async () => {
    const wrapper = await mountKit(ProBadge, { props: { plan: 'business' } })
    const badge = wrapper.get('[data-testid="pro-badge"]')
    expect(badge.text()).toBe('Business')
    expect(badge.classes()).toContain('pro-badge--business')
    expect(badge.classes()).not.toContain('pro-badge--pro')
  })
})

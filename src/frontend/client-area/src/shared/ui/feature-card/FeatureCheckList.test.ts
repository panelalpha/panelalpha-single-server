import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import FeatureCheckList from './FeatureCheckList.vue'

describe('FeatureCheckList', () => {
  it('shows a text, a title with a text and a text with a hint as before', async () => {
    const wrapper = await mountKit(FeatureCheckList, {
      props: { items: ['Plain', { title: 'Title', text: 'Body' }, { text: 'Hinted', hint: 'The hint' }] },
    })
    const lines = wrapper.findAll('li')
    expect(lines).toHaveLength(3)
    expect(lines[0]!.text()).toBe('Plain')
    expect(lines[1]!.text()).toBe('Title · Body')
    expect(lines[2]!.find('button.feature-checks__hint').attributes('aria-label')).toBe('The hint')
    expect(wrapper.find('.feature-checks__tag').exists()).toBe(false)
  })

  it('shows the text, a space and the tag of a tag item', async () => {
    const wrapper = await mountKit(FeatureCheckList, {
      props: { items: [{ text: 'Unlimited users', plan: 'pro' }, { text: 'White-label branding', plan: 'business' }] },
    })
    const lines = wrapper.findAll('li')
    expect(lines).toHaveLength(2)
    expect(lines[0]!.text()).toBe('Unlimited users Pro')
    expect(lines[0]!.get('span.feature-checks__tag').text()).toBe('Pro')
    expect(lines[0]!.get('.feature-checks__tag').classes()).toContain('feature-checks__tag--pro')
    expect(lines[1]!.get('.feature-checks__tag').text()).toBe('Business')
    expect(lines[1]!.get('.feature-checks__tag').classes()).toContain('feature-checks__tag--business')
  })

  it('puts the last word of a hint line and the button into one tail span', async () => {
    const wrapper = await mountKit(FeatureCheckList, {
      props: { items: [{ text: 'One login for all your servers', hint: 'The hint' }, { text: 'GO!', hint: 'Other hint' }] },
    })
    const lines = wrapper.findAll('li')
    expect(lines[0]!.text()).toBe('One login for all your servers')
    const tail = lines[0]!.get('span.feature-checks__hint-tail')
    expect(tail.text()).toBe('servers')
    expect(tail.get('button.feature-checks__hint').attributes('aria-label')).toBe('The hint')
    expect(lines[1]!.text()).toBe('GO!')
    expect(lines[1]!.get('.feature-checks__hint-tail').text()).toBe('GO!')
  })
})

import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AddressListHeading from './AddressListHeading.vue'
import AddressListRow from './AddressListRow.vue'

const base = { address: 'a.example.com', copyText: 'https://a.example.com/', copyLabel: 'Copy address' }

describe('AddressListRow', () => {
  it('shows a link with target and rel when href is given', async () => {
    const wrapper = await mountKit(AddressListRow, { props: { ...base, href: 'https://a.example.com/' } })
    const link = wrapper.get('a')
    expect(link.text()).toBe('a.example.com')
    expect(link.attributes('href')).toBe('https://a.example.com/')
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toBe('noopener noreferrer')
    expect(link.attributes('title')).toBe('a.example.com')
    wrapper.unmount()
  })

  it('shows plain text without href', async () => {
    const wrapper = await mountKit(AddressListRow, { props: { ...base, address: '10.0.0.1:5432' } })
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.get('.address-list__address').text()).toBe('10.0.0.1:5432')
    wrapper.unmount()
  })

  it.each(['javascript:alert(1)', 'data:text/html,x', '//evil.example.com/', 'ftp://a.example.com/'])('shows plain text, not a link, for the href %s', async href => {
    const wrapper = await mountKit(AddressListRow, { props: { ...base, href } })
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.get('.address-list__address').text()).toBe('a.example.com')
    wrapper.unmount()
  })

  it('gives the copy text, label and test ids to the buttons and the meta line', async () => {
    const wrapper = await mountKit(AddressListRow, {
      props: { ...base, copyTestId: 'row-copy', metaTestId: 'row-meta', metaTitle: 'Until tomorrow' },
      attrs: { 'data-testid': 'row' },
    })
    expect(wrapper.attributes('data-testid')).toBe('row')
    const copy = wrapper.get('[data-testid="row-copy"]')
    expect(copy.attributes('aria-label')).toBe('Copy address: a.example.com')
    const meta = wrapper.get('[data-testid="row-meta"]')
    expect(meta.attributes('title')).toBe('Until tomorrow')
    wrapper.unmount()
  })

  it('renders the meta, extra and actions slots in their places', async () => {
    const wrapper = await mountKit(AddressListRow, {
      props: { ...base, metaTestId: 'row-meta' },
      slots: {
        meta: '<i class="meta-slot">Meta</i>',
        extra: '<b class="extra-slot">Extra</b>',
        actions: '<button class="actions-slot">Go</button>',
      },
    })
    expect(wrapper.get('[data-testid="row-meta"] .meta-slot').text()).toBe('Meta')
    expect(wrapper.get('.address-list__main .extra-slot').text()).toBe('Extra')
    expect(wrapper.get('.address-list__actions .actions-slot').text()).toBe('Go')
    wrapper.unmount()
  })

  it('has no actions column without the slot', async () => {
    const wrapper = await mountKit(AddressListRow, { props: base })
    expect(wrapper.find('.address-list__actions').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('AddressListHeading', () => {
  it('puts the title in an h6 and keeps the actions outside it', async () => {
    const wrapper = await mountKit(AddressListHeading, {
      attrs: { 'data-testid': 'title' },
      slots: { default: 'Add a public URL', actions: '<button class="cancel-edit">Cancel edit</button>' },
    })
    const title = wrapper.get('h6')
    expect(title.text()).toBe('Add a public URL')
    expect(title.attributes('data-testid')).toBe('title')
    expect(wrapper.attributes('data-testid')).toBeUndefined()
    expect(wrapper.get('.cancel-edit').text()).toBe('Cancel edit')
    expect(title.find('.cancel-edit').exists()).toBe(false)
    wrapper.unmount()
  })
})

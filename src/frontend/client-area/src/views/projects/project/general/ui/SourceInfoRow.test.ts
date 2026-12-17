import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import SourceInfoRow from './SourceInfoRow.vue'

describe('SourceInfoRow', () => {
  it('renders the label and the value', async () => {
    const wrapper = await mountKit(SourceInfoRow, { props: { label: 'Repository', value: 'acme/site, main' } })

    expect(wrapper.get('.source-info-row__label').text()).toBe('Repository')
    expect(wrapper.get('.source-info-row__label').classes()).toContain('p-2')
    expect(wrapper.get('.source-info-row__value').text()).toBe('acme/site, main')
    expect(wrapper.get('.source-info-row__value').classes()).toContain('p-4')
    wrapper.unmount()
  })

  it('shows the empty text when the value is empty', async () => {
    const wrapper = await mountKit(SourceInfoRow, { props: { label: 'Database', value: '', empty: 'Not created' } })

    expect(wrapper.get('.source-info-row__value').text()).toBe('Not created')
    wrapper.unmount()
  })

  it('puts the title on the value as a native tooltip', async () => {
    const wrapper = await mountKit(SourceInfoRow, { props: { label: 'Repository', value: 'acme/site', title: 'acme/site full' } })

    expect(wrapper.get('.source-info-row__value').attributes('title')).toBe('acme/site full')
    wrapper.unmount()
  })

  it('lets the default slot replace the value text', async () => {
    const wrapper = await mountKit(SourceInfoRow, {
      props: { label: 'Files', value: 'ignored' },
      slots: { default: '<em data-testid="custom">custom</em>' },
    })

    expect(wrapper.get('.source-info-row__value [data-testid="custom"]').text()).toBe('custom')
    expect(wrapper.text()).not.toContain('ignored')
    wrapper.unmount()
  })

  it('shows the row button next to the value', async () => {
    const wrapper = await mountKit(SourceInfoRow, {
      props: { label: 'Database', value: 'MySQL 8' },
      slots: { action: '<button data-testid="manage">Manage</button>' },
    })

    expect(wrapper.find('.source-info-row__action [data-testid="manage"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows a skeleton and hides the value and the action while loading', async () => {
    const wrapper = await mountKit(SourceInfoRow, {
      props: { label: 'Database', value: 'MySQL 8', loading: true },
      slots: { action: '<button data-testid="manage">Manage</button>' },
    })

    expect(wrapper.find('.source-info-row__skeleton').exists()).toBe(true)
    expect(wrapper.find('.v-skeleton-loader').exists()).toBe(true)
    expect(wrapper.find('.source-info-row__value').exists()).toBe(false)
    expect(wrapper.find('[data-testid="manage"]').exists()).toBe(false)
    expect(wrapper.find('.source-info-row__action').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows one text bone and no value line while loading', async () => {
    const wrapper = await mountKit(SourceInfoRow, { props: { label: 'Database', value: 'MySQL 8', loading: true } })

    expect(wrapper.get('.source-info-row__skeleton').findAll('.v-skeleton-loader__text')).toHaveLength(1)
    expect(wrapper.find('.source-info-row__value').exists()).toBe(false)
    wrapper.unmount()
  })
})

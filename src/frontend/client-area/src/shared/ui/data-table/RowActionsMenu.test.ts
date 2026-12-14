import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import RowActionsMenu from './RowActionsMenu.vue'

const ITEMS = [
  { id: 'edit', label: 'Edit', icon: '$edit', testid: 'row-edit' },
  { id: 'delete', label: 'Delete', icon: '$thrash', testid: 'row-delete', destructive: true },
]

async function openMenu () {
  const wrapper = await mountKit(RowActionsMenu, { props: { items: ITEMS, label: 'Actions for CI', testid: 'row-actions', menuTestid: 'row-menu' }, attachTo: document.body })
  await wrapper.get('[data-testid="row-actions"]').trigger('click')
  await flushPromises()
  return wrapper
}

describe('RowActionsMenu', () => {
  it('opens from an icon-only ⋮ button named by its label', async () => {
    const wrapper = await openMenu()

    const button = wrapper.get('[data-testid="row-actions"]')
    expect(button.attributes('aria-label')).toBe('Actions for CI')
    expect(button.text()).toBe('')
    expect(document.querySelector('[data-testid="row-menu"]')!.classList).toContain('row-actions-menu')
    wrapper.unmount()
  })

  it('puts each icon left of its label on one line, the destructive action alone in the error colour', async () => {
    const wrapper = await openMenu()

    const items = [...document.querySelectorAll<HTMLElement>('[data-testid="row-menu"] .v-list-item')]
    expect(items.map(item => item.dataset.testid)).toEqual(['row-edit', 'row-delete'])
    for (const item of items) {
      const prepend = item.querySelector('.v-list-item__prepend')!
      const content = item.querySelector('.v-list-item__content')!
      expect(prepend.querySelector('.v-icon')).not.toBeNull()
      expect(content.querySelector('.v-icon')).toBeNull()
      expect(prepend.compareDocumentPosition(content) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    }
    expect(items.map(item => item.querySelector('.v-list-item-title')!.textContent!.trim())).toEqual(['Edit', 'Delete'])
    expect(items.map(item => item.classList.contains('text-error'))).toEqual([false, true])
    expect(items.some(item => item.classList.contains('text-primary'))).toBe(false)
    wrapper.unmount()
  })

  it('names the chosen action', async () => {
    const wrapper = await openMenu()

    document.querySelector<HTMLElement>('[data-testid="row-delete"]')!.click()
    await flushPromises()
    expect(wrapper.emitted('select')).toEqual([['delete']])
    wrapper.unmount()
  })
})

import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import EditableSelect from './EditableSelect.vue'

const items = [{ title: 'English', value: 'en' }, { title: 'Polish', value: 'pl_PL' }]

async function mountEditor (props: Record<string, unknown> = {}) {
  const wrapper = await mountKit(EditableSelect, {
    props: { modelValue: 'en', items, displayText: 'English', loading: false, ariaLabel: 'Language', ...props },
    attrs: { 'data-testid': 'editor' },
    attachTo: document.body,
  })
  await flushPromises()
  return wrapper
}

type Wrapper = Awaited<ReturnType<typeof mountEditor>>

const select = (wrapper: Wrapper) => wrapper.findComponent({ name: 'VSelect' })
const saveButton = (wrapper: Wrapper) => wrapper.find('button[aria-label="button.save"]')
const cancelButton = (wrapper: Wrapper) => wrapper.find('button[aria-label="button.cancel"]')

describe('EditableSelect', () => {
  it('shows the text and the pencil, and no select until it is opened', async () => {
    const wrapper = await mountEditor()

    expect(wrapper.attributes('data-testid')).toBe('editor')
    expect(wrapper.text()).toContain('English')
    expect(wrapper.find('.edit-icon--edit').exists()).toBe(true)
    expect(select(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('opens on a click', async () => {
    const wrapper = await mountEditor()

    await wrapper.find('.info-panel__data').trigger('click')

    expect(select(wrapper).exists()).toBe(true)
    wrapper.unmount()
  })

  it('opens on Enter', async () => {
    const wrapper = await mountEditor()

    await wrapper.find('.info-panel__data').trigger('keydown.enter')

    expect(select(wrapper).exists()).toBe(true)
    wrapper.unmount()
  })

  it('opens on Space', async () => {
    const wrapper = await mountEditor()

    await wrapper.find('.info-panel__data').trigger('keydown.space')

    expect(select(wrapper).exists()).toBe(true)
    wrapper.unmount()
  })

  it('names the closed value with the label and the shown value', async () => {
    const wrapper = await mountEditor()

    expect(wrapper.find('.info-panel__data').attributes('aria-label')).toBe('Language: English')
    wrapper.unmount()
  })

  it('moves focus into the select when it opens', async () => {
    const wrapper = await mountEditor()

    await wrapper.find('.info-panel__data').trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(select(wrapper).find('input[role="combobox"]').element)
    wrapper.unmount()
  })

  it('moves focus back to the value when the close button closes it', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')
    await flushPromises()

    await cancelButton(wrapper).trigger('click')
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.find('.info-panel__data').element)
    wrapper.unmount()
  })

  it('moves focus back to the value when a save ends and focus is nowhere', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')
    await flushPromises()
    await wrapper.setProps({ loading: true })
    // The disabled controls drop focus to the page, as in a browser.
    ;(document.activeElement as HTMLElement | null)?.blur()

    await wrapper.setProps({ loading: false })
    await flushPromises()

    expect(document.activeElement).toBe(wrapper.find('.info-panel__data').element)
    wrapper.unmount()
  })

  it('does not take focus back when the user moved it elsewhere during a save', async () => {
    const wrapper = await mountEditor()
    const other = document.createElement('button')
    document.body.append(other)
    await wrapper.find('.info-panel__data').trigger('click')
    await flushPromises()
    await wrapper.setProps({ loading: true })
    other.focus()

    await wrapper.setProps({ loading: false })
    await flushPromises()

    expect(document.activeElement).toBe(other)
    other.remove()
    wrapper.unmount()
  })

  it('emits a changed value once when the check is pressed', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')

    select(wrapper).vm.$emit('update:model-value', 'pl_PL')
    await wrapper.vm.$nextTick()
    await saveButton(wrapper).trigger('click')

    expect(wrapper.emitted('update:model-value')).toEqual([['pl_PL']])
    wrapper.unmount()
  })

  it('does not emit the value it already has, and closes', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')

    await saveButton(wrapper).trigger('click')

    expect(wrapper.emitted('update:model-value')).toBeUndefined()
    expect(select(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('closes without emitting on the close button', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')
    select(wrapper).vm.$emit('update:model-value', 'pl_PL')
    await wrapper.vm.$nextTick()

    await cancelButton(wrapper).trigger('click')

    expect(wrapper.emitted('update:model-value')).toBeUndefined()
    expect(select(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('closes without emitting on Esc', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')

    await wrapper.find('.info-panel__input').trigger('keydown.esc')

    expect(wrapper.emitted('update:model-value')).toBeUndefined()
    expect(select(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('stays open while loading and closes when loading ends', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')

    await wrapper.setProps({ loading: true })
    expect(select(wrapper).exists()).toBe(true)
    expect(saveButton(wrapper).attributes('disabled')).toBeDefined()
    expect(cancelButton(wrapper).attributes('disabled')).toBeDefined()

    await wrapper.setProps({ loading: false })
    expect(select(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('starts from the current value when it is opened again', async () => {
    const wrapper = await mountEditor()
    await wrapper.find('.info-panel__data').trigger('click')
    select(wrapper).vm.$emit('update:model-value', 'pl_PL')
    await wrapper.vm.$nextTick()
    await cancelButton(wrapper).trigger('click')

    await wrapper.find('.info-panel__data').trigger('click')

    expect(select(wrapper).props('modelValue')).toBe('en')
    wrapper.unmount()
  })
})

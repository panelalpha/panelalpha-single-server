import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { VColorPicker } from 'vuetify/components'
import { mountKit } from '@/test/mount-kit'
import StyleManagerEditor from './StyleManagerEditor.vue'

describe('StyleManagerEditor', () => {
  afterEach(() => {
    vi.useRealTimers()
  })

  async function mountEditor () {
    setActivePinia(createPinia())
    const wrapper = await mountKit(StyleManagerEditor, { props: { colorKey: 'base', currentColor: '#07C07E' }, attachTo: document.body })
    await wrapper.find('.v-btn').trigger('click')
    await flushPromises()
    return wrapper
  }

  it('sends the last color of a drag once per frame (audit C9)', async () => {
    vi.useFakeTimers({ toFake: ['requestAnimationFrame', 'cancelAnimationFrame'] })
    const wrapper = await mountEditor()
    const picker = wrapper.findComponent(VColorPicker)

    picker.vm.$emit('update:modelValue', '#111111')
    picker.vm.$emit('update:modelValue', '#222222')
    picker.vm.$emit('update:modelValue', '#333333')
    expect(wrapper.emitted('update:current-color')).toBeUndefined()

    vi.advanceTimersToNextFrame()
    expect(wrapper.emitted('update:current-color')).toEqual([[{ index: 'base', item: '#333333' }]])
    wrapper.unmount()
  })

  it('sends a pending color when it unmounts before the frame', async () => {
    vi.useFakeTimers({ toFake: ['requestAnimationFrame', 'cancelAnimationFrame'] })
    const wrapper = await mountEditor()
    wrapper.findComponent(VColorPicker).vm.$emit('update:modelValue', '#444444')
    wrapper.unmount()
    expect(wrapper.emitted('update:current-color')).toEqual([[{ index: 'base', item: '#444444' }]])
  })

  it('keeps the HEX typed into the picker, not the new hue on the old saturation (SSB test O4)', async () => {
    vi.useFakeTimers({ toFake: ['requestAnimationFrame', 'cancelAnimationFrame'] })
    const wrapper = await mountEditor()
    const input = document.querySelector<HTMLInputElement>('.v-color-picker-edit input')!
    input.value = '#C2185B'
    input.dispatchEvent(new Event('change'))
    await flushPromises()

    // Before the frame passes it up, the picker already holds the typed colour: its HEX field shows it, so nothing
    // re-sends the mix of the typed hue and #07C07E's saturation and value (#C00750).
    expect(wrapper.findComponent(VColorPicker).props('modelValue')).toBe('#C2185B')
    expect(input.value).toBe('#C2185B')

    vi.advanceTimersToNextFrame()
    expect(wrapper.emitted('update:current-color')).toEqual([[{ index: 'base', item: '#C2185B' }]])
    wrapper.unmount()
  })

  it('follows a colour set from outside (Restore Default, a predefined group)', async () => {
    const wrapper = await mountEditor()
    await wrapper.setProps({ currentColor: '#1FD895' })
    await flushPromises()
    expect(wrapper.findComponent(VColorPicker).props('modelValue')).toBe('#1FD895')
    wrapper.unmount()
  })
})

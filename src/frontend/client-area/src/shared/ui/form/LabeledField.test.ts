import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { VSelect, VTextarea, VTextField } from 'vuetify/components'
import { mountKit } from '@/test/mount-kit'
import LabeledField from './LabeledField.vue'

/** The element an `aria-labelledby` names. */
function labelOf (id: string): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[id="${CSS.escape(id)}"]`)
}

describe('LabeledField', () => {
  it('renders the label above the slot', async () => {
    const wrapper = await mountKit(defineComponent({
      render: () => h(LabeledField, { label: 'Name' }, { default: () => h('input', { class: 'ctl' }) }),
    }))
    const label = wrapper.find('label.labeled-field__label')
    expect(label.text()).toBe('Name')
    expect(label.classes()).toEqual(expect.arrayContaining(['base--text', 'p-3']))
    expect(label.element.nextElementSibling?.classList.contains('ctl')).toBe(true)
    expect(wrapper.element.classList.contains('labeled-field')).toBe(true)
    expect(label.attributes('for')).toBeUndefined()
    wrapper.unmount()
  })

  it('puts the label test id on the label only when given', async () => {
    const withId = await mountKit(LabeledField, { props: { label: 'X', labelTestid: 'lbl' } })
    expect(withId.find('label').attributes('data-testid')).toBe('lbl')
    withId.unmount()

    const withoutId = await mountKit(LabeledField, { props: { label: 'X' } })
    expect(withoutId.find('label').attributes('data-testid')).toBeUndefined()
    withoutId.unmount()
  })

  it('appends the label-append slot after the text', async () => {
    const wrapper = await mountKit(defineComponent({
      render: () => h(LabeledField, { label: 'Name' }, {
        'default': () => h('input'),
        'label-append': () => h('span', { class: 'help' }, '?'),
      }),
    }))
    const label = wrapper.find('label.labeled-field__label')
    expect(label.find('.help').exists()).toBe(true)
    expect(label.element.textContent ?? '').toMatch(/^Name\s+\?$/)
    wrapper.unmount()
  })

  it('lets class fall through to the root', async () => {
    const wrapper = await mountKit(LabeledField, { props: { label: 'X' }, attrs: { class: 'mt-4' } })
    expect(wrapper.element.classList.contains('labeled-field')).toBe(true)
    expect(wrapper.element.classList.contains('mt-4')).toBe(true)
    wrapper.unmount()
  })

  // Vuetify points the input at `<input id>-label`, which it renders only for its own `label`.
  it.each([
    ['text field', VTextField, 'input'],
    ['textarea', VTextarea, 'textarea'],
    ['select', VSelect, 'input'],
  ] as const)('names a %s without its own label', async (_, control, tag) => {
    const wrapper = await mountKit(defineComponent({
      render: () => h(LabeledField, { label: 'Host' }, { default: () => h(control, { variant: 'outlined', singleLine: true }) }),
    }), { attachTo: document.body })
    await nextTick()
    const input = wrapper.get(`.v-field ${tag}`).element
    const target = input.getAttribute('aria-labelledby')!
    const label = wrapper.get('label.labeled-field__label').element
    expect(labelOf(target)).toBe(label)
    expect(label.getAttribute('for')).toBe(input.id)
    expect(label.textContent).toBe('Host')
    wrapper.unmount()
  })

  it('keeps the id of a field that renders its own label', async () => {
    const wrapper = await mountKit(defineComponent({
      render: () => h(LabeledField, { label: 'Outer' }, { default: () => h(VTextField, { label: 'Inner' }) }),
    }), { attachTo: document.body })
    await nextTick()
    const target = wrapper.get('.v-field input').attributes('aria-labelledby')!
    expect(labelOf(target)?.textContent).toContain('Inner')
    expect(wrapper.get('label.labeled-field__label').attributes('id')).toBeUndefined()
    wrapper.unmount()
  })

  it('names a control that appears after the first render', async () => {
    const ready = ref(false)
    const wrapper = await mountKit(defineComponent({
      render: () => h(LabeledField, { label: 'Port' }, {
        default: () => (ready.value ? h(VTextField, { singleLine: true }) : h('div', { class: 'skeleton' })),
      }),
    }), { attachTo: document.body })
    expect(wrapper.get('label.labeled-field__label').attributes('id')).toBeUndefined()
    ready.value = true
    await nextTick()
    await nextTick()
    const target = wrapper.get('.v-field input').attributes('aria-labelledby')!
    expect(labelOf(target)).toBe(wrapper.get('label.labeled-field__label').element)
    wrapper.unmount()
  })
})

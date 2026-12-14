import type { VueWrapper } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { mountKit } from '@/test/mount-kit'
import AddNewLabel from './AddNewLabel.vue'
import AssignExistingLabel from './AssignExistingLabel.vue'

const labels = [
  { id: 1, title: 'Production', color: '#07C07E', in_use: false },
]

async function mountAssign (): Promise<VueWrapper> {
  return mountKit(AssignExistingLabel, {
    props: { instanceLabels: [], availableLabels: labels },
    attachTo: document.body,
  })
}

async function type (wrapper: VueWrapper, text: string): Promise<void> {
  const input = wrapper.find<HTMLInputElement>('.custom-input input')
  input.element.focus()
  await input.setValue(text)
}

function addNewButton (wrapper: VueWrapper): ReturnType<VueWrapper['find']> {
  return wrapper.find('.custom-button')
}

describe('Add Tags: typed text goes to the new tag', () => {
  it('"Add New" hands over the text typed in the search, after the field lost focus', async () => {
    const wrapper = await mountAssign()
    await type(wrapper, '  Staging ')

    const button = addNewButton(wrapper)
    ;(button.element as HTMLElement).focus()
    await nextTick()
    await button.trigger('click')

    expect(wrapper.emitted('change-view')).toEqual([['Staging']])
  })

  it('cleared text hands over nothing', async () => {
    const wrapper = await mountAssign()
    await type(wrapper, 'Staging')
    await type(wrapper, '')

    await addNewButton(wrapper).trigger('click')

    expect(wrapper.emitted('change-view')).toEqual([['']])
  })

  it('the Add panel opens with the handed-over name', async () => {
    const wrapper = await mountKit(AddNewLabel, { props: { initialTitle: 'Staging' } })

    expect(wrapper.find<HTMLInputElement>('.add-new-tag-input input').element.value).toBe('Staging')
  })

  it('the Add panel opens empty without one', async () => {
    const wrapper = await mountKit(AddNewLabel)

    expect(wrapper.find<HTMLInputElement>('.add-new-tag-input input').element.value).toBe('')
  })
})

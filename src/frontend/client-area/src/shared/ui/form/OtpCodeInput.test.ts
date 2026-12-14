import { describe, expect, it } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mountKit } from '@/test/mount-kit'
import OtpCodeInput from './OtpCodeInput.vue'

// Host with a v-model like a dialog has, so `clear()` and typing run against real state.
function host (props: Record<string, unknown> = {}) {
  const completed: string[] = []
  const value = ref('')
  const Host = defineComponent({
    setup: (_p, { expose }) => {
      const child = ref<{ clear: () => Promise<void> } | null>(null)
      expose({ child, value })
      return () => h(OtpCodeInput, {
        'ref': child,
        'modelValue': value.value,
        'onUpdate:modelValue': (v: string) => {
          value.value = v
        },
        'onComplete': (c: string) => completed.push(c),
        ...props,
      })
    },
  })
  return { Host, completed, value }
}

async function mountOtp (props: Record<string, unknown> = {}) {
  const ctx = host(props)
  const wrapper = await mountKit(ctx.Host, { attachTo: document.body })
  const input = wrapper.find('input.v-otp-input__input')
  return { ...ctx, wrapper, input }
}

describe('OtpCodeInput', () => {
  it('renders 6 cells', async () => {
    const { wrapper } = await mountOtp()
    expect(wrapper.findAll('[data-otp-index]').length).toBe(6)
    wrapper.unmount()
  })

  it('emits complete once after the 6th digit typed', async () => {
    const { wrapper, input, completed, value } = await mountOtp()
    await input.setValue('12345')
    expect(completed).toEqual([])
    await input.setValue('123456')
    expect(value.value).toBe('123456')
    expect(completed).toEqual(['123456'])
    wrapper.unmount()
  })

  it('does not emit for 5 digits', async () => {
    const { wrapper, input, completed } = await mountOtp()
    await input.setValue('12345')
    expect(completed).toEqual([])
    wrapper.unmount()
  })

  it.each([
    ['123456', '123456'],
    ['123 456', '123456'],
    ['123-456', '123456'],
  ])('paste of "%s" keeps the digits', async (text, digits) => {
    const { wrapper, input, completed, value } = await mountOtp()
    const event = new Event('paste', { bubbles: true, cancelable: true })
    Object.defineProperty(event, 'clipboardData', { value: { getData: () => text } })
    input.element.dispatchEvent(event)
    await input.element.dispatchEvent(new Event('input', { bubbles: true }))
    await wrapper.vm.$nextTick()
    expect(value.value).toBe(digits)
    expect(completed).toEqual([digits])
    wrapper.unmount()
  })

  it('ignores letters', async () => {
    const { wrapper, input, completed, value } = await mountOtp()
    await input.setValue('ab12cd')
    expect(value.value).toBe('12')
    expect(completed).toEqual([])
    wrapper.unmount()
  })

  it('renders the error under the cells with role alert', async () => {
    const { wrapper } = await mountOtp({ errorMessage: 'The code is not correct.' })
    const alert = wrapper.find('[role="alert"]')
    expect(alert.text()).toBe('The code is not correct.')
    expect(wrapper.find('.v-otp-input').element.compareDocumentPosition(alert.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    wrapper.unmount()
  })

  it('shows no alert without an error', async () => {
    const { wrapper } = await mountOtp()
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('clear() empties the value and focuses the input', async () => {
    const { wrapper, input, value } = await mountOtp({ autofocus: false })
    await input.setValue('123')
    expect(value.value).toBe('123')
    ;(document.activeElement as HTMLElement | null)?.blur()
    await (wrapper.vm as unknown as { child: { clear: () => Promise<void> } }).child.clear()
    expect(value.value).toBe('')
    expect(document.activeElement).toBe(input.element)
    wrapper.unmount()
  })

  it('disabled blocks input', async () => {
    const { wrapper, input } = await mountOtp({ disabled: true })
    expect((input.element as HTMLInputElement).disabled).toBe(true)
    wrapper.unmount()
  })
})

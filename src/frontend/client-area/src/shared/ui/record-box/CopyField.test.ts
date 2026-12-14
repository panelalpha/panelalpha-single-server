import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import CopyField from './CopyField.vue'

describe('CopyField', () => {
  const writeText = vi.fn<(text: string) => Promise<void>>()

  beforeEach(() => {
    writeText.mockReset()
    writeText.mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
  })

  afterEach(() => {
    Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('shows the value in a read-only field and copies it with the button beside it', async () => {
    const wrapper = await mountKit(CopyField, { props: { value: 'https://panel.test/api', valueTestid: 'value', copyTestid: 'copy' } })
    const input = wrapper.get('[data-testid="value"] input').element as HTMLInputElement
    expect(input.value).toBe('https://panel.test/api')
    expect(input.readOnly).toBe(true)
    expect(wrapper.find('[data-testid="value"] button').exists()).toBe(false)

    const button = wrapper.get('[data-testid="copy"]')
    expect(button.attributes('aria-label')).toBe('button.copy')
    expect(button.classes()).toEqual(expect.arrayContaining(['v-btn--icon', 'v-btn--size-large', 'v-btn--variant-outlined']))
    await button.trigger('click')
    await flushPromises()
    expect(writeText).toHaveBeenCalledWith('https://panel.test/api')
    wrapper.unmount()
  })

  it('names what it copies when told', async () => {
    const wrapper = await mountKit(CopyField, { props: { value: 'v', copyTestid: 'copy', copyLabel: 'Copy URL' } })
    expect(wrapper.get('[data-testid="copy"]').attributes('aria-label')).toBe('Copy URL')
    wrapper.unmount()
  })
})

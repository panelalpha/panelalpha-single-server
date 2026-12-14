import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import DeployCancelAction from './DeployCancelAction.vue'

const q = (wrapper: { element: Element }, id: string) => document.body.querySelector(`[data-testid="${CSS.escape(id)}"]`) ?? wrapper.element.querySelector(`[data-testid="${CSS.escape(id)}"]`)

async function mountAction (props: Record<string, unknown> = {}) {
  const wrapper = await mountKit(DeployCancelAction, {
    props: { cancelling: false, ...props },
    attachTo: document.body,
  })
  return wrapper
}

describe('DeployCancelAction', () => {
  it('shows the cancel button, then the confirm row after a click', async () => {
    const wrapper = await mountAction({ 'confirming': false, 'onUpdate:confirming': (value: boolean) => wrapper.setProps({ confirming: value }) })
    expect(q(wrapper, 'deploy-logs-cancel')?.textContent?.trim()).toBe('deployLogs.cancelDeploy')
    ;(q(wrapper, 'deploy-logs-cancel') as HTMLElement).click()
    await wrapper.vm.$nextTick()
    expect(q(wrapper, 'deploy-logs-cancel')).toBeNull()
    expect(wrapper.find('.text-error').text()).toBe('deployLogs.cancelConfirmTitle')
    wrapper.unmount()
  })

  it('emits confirm and backs out through Cancel', async () => {
    const wrapper = await mountAction({ 'confirming': true, 'onUpdate:confirming': (value: boolean) => wrapper.setProps({ confirming: value }) })
    ;(q(wrapper, 'deploy-logs-cancel-confirm') as HTMLElement).click()
    expect(wrapper.emitted('confirm')).toHaveLength(1)
    const back = [...wrapper.element.querySelectorAll('.v-btn')].find(button => button.textContent?.trim() === 'button.cancel')!
    ;(back as HTMLElement).click()
    await wrapper.vm.$nextTick()
    expect(wrapper.emitted('update:confirming')?.[0]).toEqual([false])
    expect(q(wrapper, 'deploy-logs-cancel')).not.toBeNull()
    wrapper.unmount()
  })

  it('does not emit confirm again while the cancel is in flight', async () => {
    const wrapper = await mountAction({ confirming: true, cancelling: true })
    ;(q(wrapper, 'deploy-logs-cancel-confirm') as HTMLElement).click()
    expect(wrapper.emitted('confirm')).toBeUndefined()
    wrapper.unmount()
  })

  it('keeps the confirm row small and inline at the default size', async () => {
    const wrapper = await mountAction({ confirming: true })
    const question = wrapper.get('span.text-error')
    expect(question.classes()).toContain('mr-2')
    expect(question.element.parentElement?.classList.contains('d-flex')).toBe(true)
    const buttons = [...wrapper.element.querySelectorAll('.v-btn')]
    expect(buttons).toHaveLength(2)
    expect(buttons.every(button => button.classList.contains('v-btn--size-small'))).toBe(true)
    expect(buttons[1]?.classList.contains('v-btn--variant-text')).toBe(true)
    wrapper.unmount()
  })

  it('scales the confirm row with the x-large size and puts the question on its own line', async () => {
    const wrapper = await mountAction({ confirming: true, size: 'x-large' })
    const question = wrapper.get('span.text-error')
    expect(question.classes()).toContain('deploy-cancel-action__question')
    expect(question.element.parentElement?.classList.contains('deploy-cancel-action--x-large')).toBe(true)
    const confirm = q(wrapper, 'deploy-logs-cancel-confirm') as HTMLElement
    expect(confirm.classList.contains('v-btn--size-x-large')).toBe(true)
    expect(confirm.classList.contains('btn-xx-large')).toBe(true)
    expect(confirm.style.width).toBe('210px')
    const back = [...wrapper.element.querySelectorAll('.v-btn')].find(button => button.textContent?.trim() === 'button.cancel') as HTMLElement
    expect(back.classList.contains('v-btn--size-x-large')).toBe(true)
    expect(back.classList.contains('v-btn--variant-outlined')).toBe(true)
    expect(back.classList.contains('ml-6')).toBe(false)
    expect(back.style.width).toBe('210px')
    wrapper.unmount()
  })

  it('takes test ids and the x-large size', async () => {
    const wrapper = await mountAction({ size: 'x-large', cancelTestid: 'custom-cancel', confirmTestid: 'custom-confirm' })
    const button = q(wrapper, 'custom-cancel') as HTMLElement
    expect(button).not.toBeNull()
    expect(button.classList.contains('btn-xx-large')).toBe(true)
    expect(button.style.width).toBe('210px')
    wrapper.unmount()
  })
})

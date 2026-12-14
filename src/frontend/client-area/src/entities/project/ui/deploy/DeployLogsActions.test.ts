import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import DeployLogsActions from './DeployLogsActions.vue'

const base = { running: true, cancelling: false, downloadLogId: 5, downloading: false }
const q = (id: string) => document.body.querySelector<HTMLElement>(`[data-testid="${CSS.escape(id)}"]`)

describe('DeployLogsActions', () => {
  it('shows cancel only while running, download only with a log id', async () => {
    const wrapper = await mountKit(DeployLogsActions, { props: { ...base, running: false, downloadLogId: null }, attachTo: document.body })
    expect(q('deploy-logs-cancel')).toBeNull()
    expect(q('deploy-logs-download')).toBeNull()
    expect(q('deploy-logs-close')).not.toBeNull()
    wrapper.unmount()
  })

  it('emits cancel-deploy after the confirmation, download and close', async () => {
    const wrapper = await mountKit(DeployLogsActions, {
      props: { ...base, 'confirming': true, 'onUpdate:confirming': (value: boolean) => wrapper.setProps({ confirming: value }) },
      attachTo: document.body,
    })
    q('deploy-logs-cancel-confirm')!.click()
    q('deploy-logs-download')!.click()
    q('deploy-logs-close')!.click()
    expect(wrapper.emitted('cancel-deploy')).toHaveLength(1)
    expect(wrapper.emitted('download')).toHaveLength(1)
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('disables Close and honours test id overrides', async () => {
    const wrapper = await mountKit(DeployLogsActions, {
      props: { ...base, closeDisabled: true, testids: { cancel: 'a', confirm: 'b', download: 'c', close: 'd' } },
      attachTo: document.body,
    })
    expect(q('a')).not.toBeNull()
    expect(q('c')).not.toBeNull()
    expect(q('d')!.hasAttribute('disabled') || q('d')!.classList.contains('v-btn--disabled')).toBe(true)
    expect(q('deploy-logs-close')).toBeNull()
    wrapper.unmount()
  })
})

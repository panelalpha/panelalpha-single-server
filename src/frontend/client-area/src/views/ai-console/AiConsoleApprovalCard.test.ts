import type { PendingApproval } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AiConsoleApprovalCard from './AiConsoleApprovalCard.vue'

const one: PendingApproval[] = [{ id: 't1', tool: 'domain_create', arguments: { domain: 'a.test' }, reason: 'Adds a domain' }]
const two: PendingApproval[] = [
  ...one,
  { id: 't2', tool: 'ssl_cert_request', arguments: { domain: 'a.test' }, reason: null },
]

describe('AiConsoleApprovalCard', () => {
  it('approves the one waiting change', async () => {
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: one, busy: false } })
    await flushPromises()

    expect(wrapper.text()).toContain('Adds a domain')
    expect(wrapper.text()).toContain('a.test')
    await wrapper.get('[data-testid="ai-console-approve-all"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ t1: true }, {}, []]])
    wrapper.unmount()
  })

  it('opens a reason box on Reject and sends the reason with the rejection', async () => {
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: one, busy: false } })
    await flushPromises()

    expect(wrapper.find('[data-testid="ai-console-reject-reason-all"]').exists()).toBe(false)
    await wrapper.get('[data-testid="ai-console-reject-all"]').trigger('click')
    const box = wrapper.get('[data-testid="ai-console-reject-reason-all"]')
    expect(box.text()).toContain('heading.aiConsole.approval.rejectReason.label')
    expect(wrapper.find('[data-testid="ai-console-approve-all"]').exists()).toBe(false)

    await box.get('textarea').setValue('  Use the staging project instead ')
    await box.get('[data-testid="ai-console-reject-reason-submit"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ t1: false }, { t1: 'Use the staging project instead' }, []]])
    wrapper.unmount()
  })

  it('rejects without a reason as before, and Cancel closes the box', async () => {
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: one, busy: false } })
    await flushPromises()

    await wrapper.get('[data-testid="ai-console-reject-all"]').trigger('click')
    await wrapper.get('[data-testid="ai-console-reject-reason-cancel"]').trigger('click')
    expect(wrapper.find('[data-testid="ai-console-reject-reason-all"]').exists()).toBe(false)
    expect(wrapper.emitted('decide')).toBeUndefined()

    await wrapper.get('[data-testid="ai-console-reject-all"]').trigger('click')
    await wrapper.get('[data-testid="ai-console-reject-reason-submit"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ t1: false }, {}, []]])
    wrapper.unmount()
  })

  it('rejects one of several calls with its own reason and sends the choices', async () => {
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: two, busy: false } })
    await flushPromises()

    await wrapper.get('[data-testid="ai-console-approval-reject-t2"]').trigger('click')
    const box = wrapper.get('[data-testid="ai-console-reject-reason-t2"]')
    await box.get('textarea').setValue('Not on this domain')
    await box.get('[data-testid="ai-console-reject-reason-submit"]').trigger('click')
    expect(wrapper.find('[data-testid="ai-console-reject-reason-t2"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="ai-console-approval-reject-t2"]').attributes('aria-pressed')).toBe('true')
    expect(wrapper.text()).toContain('Not on this domain')

    await wrapper.get('[data-testid="ai-console-approve-selection"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ t1: true, t2: false }, { t2: 'Not on this domain' }, []]])
    wrapper.unmount()
  })

  it('gives one reason to every call on Reject all', async () => {
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: two, busy: false } })
    await flushPromises()

    await wrapper.get('[data-testid="ai-console-reject-all"]').trigger('click')
    await wrapper.get('[data-testid="ai-console-reject-reason-all"] textarea').setValue('Wait until Monday')
    await wrapper.get('[data-testid="ai-console-reject-reason-submit"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ t1: false, t2: false }, { t1: 'Wait until Monday', t2: 'Wait until Monday' }, []]])
    wrapper.unmount()
  })

  it('offers "Allow … for this chat" only for a grantable call, and sends it as approved and allowed', async () => {
    const plain = await mountKit(AiConsoleApprovalCard, { props: { approvals: one, busy: false } })
    await flushPromises()
    expect(plain.find('[data-testid="ai-console-approve-allow"]').exists()).toBe(false)
    plain.unmount()

    const ssh: PendingApproval[] = [{ id: 's1', tool: 'ssh_run', arguments: { command: 'ls' }, reason: null, grantable: true }]
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: ssh, busy: false } })
    await flushPromises()
    const allow = wrapper.get('[data-testid="ai-console-approve-allow"]')
    expect(allow.text()).toContain('heading.aiConsole.approval.allowForChat')
    await allow.trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ s1: true }, {}, ['s1']]])
    wrapper.unmount()
  })

  it('allows a grantable call of several on its own and keeps the others plain', async () => {
    const mixed: PendingApproval[] = [
      { id: 's1', tool: 'ssh_run', arguments: {}, reason: null, grantable: true },
      { id: 'd1', tool: 'project_delete', arguments: { name: 'shop' }, reason: null, grantable: false },
    ]
    const wrapper = await mountKit(AiConsoleApprovalCard, { props: { approvals: mixed, busy: false } })
    await flushPromises()

    expect(wrapper.find('[data-testid="ai-console-approve-allow"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-approval-allow-d1"]').exists()).toBe(false)
    await wrapper.get('[data-testid="ai-console-approval-allow-s1"]').trigger('click')
    expect(wrapper.get('[data-testid="ai-console-approval-allow-s1"]').attributes('aria-pressed')).toBe('true')
    await wrapper.get('[data-testid="ai-console-approve-selection"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ s1: true, d1: true }, {}, ['s1']]])
    wrapper.unmount()
  })
})

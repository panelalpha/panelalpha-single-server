import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AiConsolePermissions from './AiConsolePermissions.vue'

describe('AiConsolePermissions', () => {
  beforeEach(() => {
    // The grant times take the session's date format.
    setActivePinia(createPinia())
  })

  it('turns auto-approve on with its warning and lists the grants with when they were made', async () => {
    const wrapper = await mountKit(AiConsolePermissions, {
      props: {
        autoApprove: false,
        grants: [
          { tool: 'ssh_run', granted_at: new Date(Date.now() - 2 * 3600 * 1000).toISOString() },
          { tool: 'file_write', granted_at: null },
        ],
      },
      attachTo: document.body,
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-auto-approve-hint"]').text()).toBe('heading.aiConsole.autoApprove.hint')
    wrapper.get<HTMLInputElement>('[data-testid="ai-console-permissions-auto-approve"] input').element.click()
    await flushPromises()
    expect(wrapper.emitted('update:auto-approve')).toEqual([[true]])

    const ssh = wrapper.get('[data-testid="ai-console-allowed-row-ssh_run"]')
    expect(ssh.text()).toContain('Heading.aiConsole.tool.sshRun.label')
    expect(ssh.text()).toContain('ssh_run')
    expect(ssh.text()).toContain('heading.aiConsole.allowed.grantedAt')
    // A grant from before the times were kept.
    expect(wrapper.get('[data-testid="ai-console-allowed-row-file_write"] .ai-permissions__when').text()).toBe('–')

    await wrapper.get('[data-testid="ai-console-allowed-revoke-ssh_run"]').trigger('click')
    expect(wrapper.emitted('revoke')).toEqual([['ssh_run']])
  })

  it('says nothing is allowed yet', async () => {
    const wrapper = await mountKit(AiConsolePermissions, { props: { autoApprove: true, grants: [] } })

    expect(wrapper.get('[data-testid="ai-console-allowed-empty"]').text()).toBe('heading.aiConsole.allowed.empty')
    expect(wrapper.get('[data-testid="ai-console-auto-approve-hint"]').classes()).toContain('ai-permissions__hint--on')
  })
})

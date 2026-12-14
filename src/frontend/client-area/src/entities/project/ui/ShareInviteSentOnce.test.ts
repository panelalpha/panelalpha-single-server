import type * as InstancesApi from '@/entities/project/share-instance.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as api from '@/entities/project/share-instance.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { resetAppEvents } from '@/shared/events/app-events'
import { mountKit } from '@/test/mount-kit'
import ShareInstanceModal from './ShareInstanceModal.vue'

vi.mock('@/entities/project/share-instance.api', async importOriginal => {
  const actual: typeof InstancesApi = await importOriginal()
  return {
    ...actual,
    inviteSharedAccess: vi.fn(),
    updateSharedAccess: vi.fn(),
    deleteSharedAccess: vi.fn(),
    resendSharedAccessInvite: vi.fn(),
    fetchInvitationSuggestions: vi.fn(),
    fetchWordpressUsers: vi.fn(),
  }
})

const invited = { email: 'typed@example.com', name: 'typed', role: 'view_only', accepted_at: null, invited_at: '2026-01-01T00:00:00.000Z' }

async function mountModal () {
  const host = document.createElement('div')
  document.body.append(host)
  const pinia = createPinia()
  setActivePinia(pinia)
  const instance = { id: 7, title: 'Site 7', sharedAccess: [], subInstances: [], owner: { name: 'Jane Doe', email: 'jane@example.com' } }
  const wrapper = await mountKit(ShareInstanceModal, {
    props: { modelValue: false, currentUserEmail: 'jane@example.com', instance },
    global: { plugins: [pinia] },
    attachTo: host,
  })
  await wrapper.setProps({ modelValue: true })
  await flushPromises()
  return wrapper
}

const bodyQuery = (selector: string) => document.body.querySelector<HTMLElement>(selector)

/** The address field's own state: the text typed into it and whether it has the focus. */
interface AddressField {
  search: string
  isFocused: boolean
}

describe('ShareInstanceModal invitations', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAppEvents()
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
    vi.mocked(api.fetchWordpressUsers).mockResolvedValue([])
    vi.mocked(api.fetchInvitationSuggestions).mockResolvedValue([])
  })

  // The field turns text it still holds into a chip when it loses the focus, so the address Invite User sent came back
  // as a pending invite and Save sent it again (answered 422 "The invitation was sent").
  it('Save after Invite User sends the typed address once', async () => {
    vi.mocked(api.inviteSharedAccess)
      .mockResolvedValueOnce([invited] as never)
      .mockRejectedValue(Object.assign(new Error('x'), { response: { status: 422, data: { message: 'The invitation was sent to typed@example.com.' } } }))
    const wrapper = await mountModal()

    const field = wrapper.findComponent({ name: 'VCombobox' }).vm as unknown as AddressField
    field.isFocused = true
    field.search = 'typed@example.com'
    await flushPromises()
    bodyQuery('[data-testid="share-invite"]')!.click()
    await flushPromises()
    expect(api.inviteSharedAccess).toHaveBeenCalledTimes(1)

    field.isFocused = false
    await flushPromises()
    expect(bodyQuery('[data-testid="share-save"]')!.textContent).toContain('button.save')
    bodyQuery('[data-testid="share-save"]')!.click()
    await flushPromises()

    expect(api.inviteSharedAccess).toHaveBeenCalledTimes(1)
    expect(useAlertsStore().activeAlerts.filter(alert => !alert.success)).toEqual([])
    expect(wrapper.emitted('update:model-value')?.at(-1)).toEqual([false])
    wrapper.unmount()
  })

  it('Save still sends an address typed after an invitation went out', async () => {
    vi.mocked(api.inviteSharedAccess)
      .mockResolvedValueOnce([invited] as never)
      .mockResolvedValueOnce([invited, { ...invited, email: 'second@example.com', name: 'second' }] as never)
    const wrapper = await mountModal()

    const field = wrapper.findComponent({ name: 'VCombobox' }).vm as unknown as AddressField
    field.isFocused = true
    field.search = 'typed@example.com'
    await flushPromises()
    bodyQuery('[data-testid="share-invite"]')!.click()
    await flushPromises()

    field.search = 'second@example.com'
    await flushPromises()
    bodyQuery('[data-testid="share-save"]')!.click()
    await flushPromises()

    expect(api.inviteSharedAccess).toHaveBeenCalledTimes(2)
    expect(vi.mocked(api.inviteSharedAccess).mock.calls[1]).toEqual([7, { role: 'view_only', emails: ['second@example.com'], apply_to_stagings: false }])
    wrapper.unmount()
  })
})

import type { WordpressUserRow } from './wordpress-users-table'
import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
import TokenCreatedPanel from '@/shared/ui/record-box/TokenCreatedPanel.vue'
import { mountKit } from '@/test/mount-kit'
import AppPasswordsModal from './AppPasswordsModal.vue'
import * as api from './wordpress-users.api'

vi.mock('./wordpress-users.api', () => ({
  listWordpressAppPasswords: vi.fn(),
  createWordpressAppPassword: vi.fn(),
  deleteWordpressAppPassword: vi.fn(),
}))

const USER = { id: 3, username: 'jan', email: 'jan@example.com', display_name: 'Jan', role: 'editor', user_registered: null, user_registered_text: '' } as WordpressUserRow
const LIST = [{ uuid: 'u-1', name: 'my-app', created: 1_700_000_000 }]

async function mountModal (canWrite = true) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const instance = { id: 8, hasManageConfigPrivilege: () => canWrite } as unknown as InstanceResource
  const wrapper = await mountKit(AppPasswordsModal, { props: { instance, user: USER, open: false }, global: { plugins: [pinia] } })
  await wrapper.setProps({ open: true })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

type Mounted = Awaited<ReturnType<typeof mountModal>>['wrapper']

/** The dialog is teleported: its content is read through the modal component. */
function inModal (wrapper: Mounted) {
  return wrapper.findComponent(BasicModal)
}

function buttonIds (wrapper: Mounted): string[] {
  return (wrapper.findComponent(BasicModal).props('buttons') as Array<{ id: string }>).map(button => button.id)
}

describe('AppPasswordsModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(api.listWordpressAppPasswords).mockResolvedValue(LIST)
    vi.mocked(api.createWordpressAppPassword).mockResolvedValue({ name: 'new-app', password: 'abcd efgh ijkl' })
    vi.mocked(api.deleteWordpressAppPassword).mockResolvedValue(undefined)
  })

  it('lists the passwords of the user when it opens', async () => {
    const { wrapper } = await mountModal()

    expect(api.listWordpressAppPasswords).toHaveBeenCalledWith(8, 3)
    expect(inModal(wrapper).findAll('[data-testid="app-passwords-row"]')).toHaveLength(1)
    expect(inModal(wrapper).text()).toContain('my-app')
    wrapper.unmount()
  })

  it('offers Create and Delete with the config privilege', async () => {
    const { wrapper } = await mountModal(true)

    expect(buttonIds(wrapper)).toEqual(['create', 'close'])
    expect(inModal(wrapper).find('[data-testid="app-passwords-delete"]').exists()).toBe(true)
    expect(inModal(wrapper).find('[data-testid="app-passwords-name"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows the list only, with no Create, no name field and no Delete, without the privilege', async () => {
    const { wrapper } = await mountModal(false)

    expect(buttonIds(wrapper)).toEqual(['close'])
    expect(inModal(wrapper).findAll('[data-testid="app-passwords-row"]')).toHaveLength(1)
    expect(inModal(wrapper).find('[data-testid="app-passwords-delete"]').exists()).toBe(false)
    expect(inModal(wrapper).find('[data-testid="app-passwords-name"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('creates a password, shows it once with the panel and returns to the list only after the confirm', async () => {
    const { wrapper } = await mountModal()

    await inModal(wrapper).find('[data-testid="app-passwords-name"] input').setValue('new-app')
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'create')
    await flushPromises()

    expect(api.createWordpressAppPassword).toHaveBeenCalledWith(8, 3, 'new-app')
    const panel = wrapper.findComponent(TokenCreatedPanel)
    expect(panel.exists()).toBe(true)
    expect(panel.props('token')).toBe('abcd efgh ijkl')
    expect(panel.props('name')).toBe('new-app')

    // Continue is off until the box is ticked.
    const continueButton = (wrapper.findComponent(BasicModal).props('buttons') as Array<{ id: string, disabled?: boolean }>).find(button => button.id === 'continue')
    expect(continueButton?.disabled).toBe(true)
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'continue')
    expect(wrapper.findComponent(TokenCreatedPanel).exists()).toBe(true)

    panel.vm.$emit('update:confirmed', true)
    await flushPromises()
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'continue')
    await flushPromises()

    expect(wrapper.findComponent(TokenCreatedPanel).exists()).toBe(false)
    expect(api.listWordpressAppPasswords).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('keeps the dialog and shows the refusal when the create fails', async () => {
    vi.mocked(api.createWordpressAppPassword).mockRejectedValue({ response: { status: 422, data: { message: 'Name is taken.' } } })
    const { wrapper, alerts } = await mountModal()

    await inModal(wrapper).find('[data-testid="app-passwords-name"] input').setValue('my-app')
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'create')
    await flushPromises()

    expect(wrapper.findComponent(TokenCreatedPanel).exists()).toBe(false)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'Name is taken.' })
    wrapper.unmount()
  })

  it('asks to confirm before it deletes, then deletes by uuid and reloads', async () => {
    const { wrapper, alerts } = await mountModal()

    await inModal(wrapper).find('[data-testid="app-passwords-delete"]').trigger('click')
    await flushPromises()
    const modal = wrapper.findComponent(BasicModal)
    expect(modal.props('confirmRequired')).toBe(true)
    expect(modal.props('confirmed')).toBe(false)

    await modal.vm.$emit('button-click', 'delete')
    await flushPromises()
    expect(api.deleteWordpressAppPassword).not.toHaveBeenCalled()

    wrapper.findComponent(BasicModalField).vm.$emit('update:modelValue', true)
    await flushPromises()
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'delete')
    await flushPromises()

    expect(api.deleteWordpressAppPassword).toHaveBeenCalledWith(8, 3, 'u-1')
    expect(api.listWordpressAppPasswords).toHaveBeenCalledTimes(2)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.appPassword.delete.success' })
    wrapper.unmount()
  })

  it('goes back to the list without a delete on Cancel', async () => {
    const { wrapper } = await mountModal()

    await inModal(wrapper).find('[data-testid="app-passwords-delete"]').trigger('click')
    await flushPromises()
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'back')
    await flushPromises()

    expect(api.deleteWordpressAppPassword).not.toHaveBeenCalled()
    expect(inModal(wrapper).findAll('[data-testid="app-passwords-row"]')).toHaveLength(1)
    wrapper.unmount()
  })
})

import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { accessTokenFixture, tokenFixture } from '@/entities/api-access/api-access.fixtures'
import { deleteToken, revokeToken } from '@/entities/mcp/mcp.api'
import { deleteUserApiToken, revokeUserApiToken } from '@/entities/user-api/user-api.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import ApiTokenConfirmModal from './ApiTokenConfirmModal.vue'

vi.mock('@/entities/user-api/user-api.api', () => ({
  revokeUserApiToken: vi.fn(),
  deleteUserApiToken: vi.fn(),
  listUserApiProjects: vi.fn(),
}))

vi.mock('@/entities/mcp/mcp.api', () => ({
  revokeToken: vi.fn(),
  deleteToken: vi.fn(),
}))

type Exposed = { open: (action: 'revoke' | 'delete', token: AccessToken) => void }

const TOKEN = accessTokenFixture({ id: 5, name: 'CI' })

async function openModal (action: 'revoke' | 'delete', kind: ApiKind = 'rest', token: AccessToken = TOKEN) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(ApiTokenConfirmModal, { props: { kind }, global: { plugins: [pinia] }, attachTo: document.body })
  ;(wrapper.vm as unknown as Exposed).open(action, token)
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

function submit (): HTMLButtonElement {
  return document.querySelector<HTMLButtonElement>('[data-testid="api-token-confirm-submit"]')!
}

async function tick (testid: string) {
  const input = document.querySelector<HTMLInputElement>(`[data-testid="${CSS.escape(testid)}"] input`)!
  input.click()
  await flushPromises()
}

describe('ApiTokenConfirmModal', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('revokes only after the confirmation and hands back the token', async () => {
    vi.mocked(revokeUserApiToken).mockResolvedValue(tokenFixture({ id: 5, name: 'CI', revoked_at: '2026-11-24T10:00:00Z' }))
    const { wrapper } = await openModal('revoke')

    expect(document.querySelector('[data-testid="api-token-revoke-modal"]')).not.toBeNull()
    expect(submit().disabled).toBe(true)
    await tick('api-token-revoke-confirm')
    submit().click()
    await flushPromises()

    expect(revokeUserApiToken).toHaveBeenCalledExactlyOnceWith(5)
    expect(wrapper.emitted('revoked')).toEqual([[TOKEN]])
    wrapper.unmount()
  })

  it('revokes and deletes an MCP token through the MCP token routes', async () => {
    vi.mocked(revokeToken).mockResolvedValue()
    vi.mocked(deleteToken).mockResolvedValue()
    const revoke = await openModal('revoke', 'mcp')
    await tick('api-token-revoke-confirm')
    submit().click()
    await flushPromises()
    expect(revokeToken).toHaveBeenCalledExactlyOnceWith(5, undefined)
    expect(revokeUserApiToken).not.toHaveBeenCalled()
    expect(revoke.wrapper.emitted('revoked')).toEqual([[TOKEN]])
    revoke.wrapper.unmount()

    const remove = await openModal('delete', 'mcp')
    await tick('api-token-delete-confirm')
    submit().click()
    await flushPromises()
    expect(deleteToken).toHaveBeenCalledExactlyOnceWith(5, undefined)
    expect(remove.wrapper.emitted('deleted')).toEqual([[TOKEN]])
    remove.wrapper.unmount()
  })

  it('revokes and deletes an MCP token on its own Engine (two Engines may number a token alike)', async () => {
    vi.mocked(revokeToken).mockResolvedValue()
    vi.mocked(deleteToken).mockResolvedValue()
    const onEngine2 = accessTokenFixture({ id: 5, name: 'CI', engine_id: 2 })

    const revoke = await openModal('revoke', 'mcp', onEngine2)
    await tick('api-token-revoke-confirm')
    submit().click()
    await flushPromises()
    expect(revokeToken).toHaveBeenCalledExactlyOnceWith(5, 2)
    expect(revoke.wrapper.emitted('revoked')).toEqual([[onEngine2]])
    revoke.wrapper.unmount()

    const remove = await openModal('delete', 'mcp', onEngine2)
    await tick('api-token-delete-confirm')
    submit().click()
    await flushPromises()
    expect(deleteToken).toHaveBeenCalledExactlyOnceWith(5, 2)
    expect(remove.wrapper.emitted('deleted')).toEqual([[onEngine2]])
    remove.wrapper.unmount()
  })

  it('deletes after the confirmation and hands back the token', async () => {
    vi.mocked(deleteUserApiToken).mockResolvedValue({ id: 5 })
    const { wrapper } = await openModal('delete')

    await tick('api-token-delete-confirm')
    submit().click()
    await flushPromises()

    expect(deleteUserApiToken).toHaveBeenCalledExactlyOnceWith(5)
    expect(wrapper.emitted('deleted')).toEqual([[TOKEN]])
    wrapper.unmount()
  })

  it('toasts a failure and emits nothing', async () => {
    vi.mocked(deleteUserApiToken).mockRejectedValue({ response: { status: 404, data: { message: 'Not found' } } })
    const { wrapper, alerts } = await openModal('delete')
    const addAlert = vi.spyOn(alerts, 'addAlert')

    await tick('api-token-delete-confirm')
    submit().click()
    await flushPromises()

    expect(addAlert).toHaveBeenCalledWith({ success: false, errorMessage: 'Not found' })
    expect(wrapper.emitted('deleted')).toBeUndefined()
    wrapper.unmount()
  })

  it('sends nothing before the confirmation, and closes on Cancel, the close button or the dialog', async () => {
    const { wrapper } = await openModal('delete')
    const card = wrapper.getComponent({ name: 'BasicModal' })
    const dialog = () => wrapper.getComponent({ name: 'AppDialog' })

    card.vm.$emit('button-click', 'confirm')
    await flushPromises()
    expect(deleteUserApiToken).not.toHaveBeenCalled()

    card.vm.$emit('button-click', 'cancel')
    await flushPromises()
    expect(dialog().props('modelValue')).toBe(false)

    ;(wrapper.vm as unknown as Exposed).open('delete', TOKEN)
    await flushPromises()
    wrapper.getComponent({ name: 'BasicModal' }).vm.$emit('modal-close')
    await flushPromises()
    expect(dialog().props('modelValue')).toBe(false)

    ;(wrapper.vm as unknown as Exposed).open('revoke', TOKEN)
    await flushPromises()
    dialog().vm.$emit('update:modelValue', false)
    await flushPromises()
    expect(dialog().props('modelValue')).toBe(false)
    expect(wrapper.emitted('deleted')).toBeUndefined()
    wrapper.unmount()
  })
})

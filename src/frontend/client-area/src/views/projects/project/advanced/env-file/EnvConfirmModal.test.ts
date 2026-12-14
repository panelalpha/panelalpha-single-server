import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import * as envFileApi from './env-file.api'
import EnvConfirmModal from './EnvConfirmModal.vue'

vi.mock('./env-file.api', async importOriginal => ({
  ...await importOriginal<typeof envFileApi>(),
  confirmEnvFile: vi.fn(),
}))

const HOSTING_ID = 77
const INSTANCE_ID = 9
const CODE_ERROR = 'The code is not correct.'

const refusal = (status: number, data: Record<string, unknown>) => ({ response: { status, data } })

async function mountModal (method: envFileApi.EnvConfirmMethod) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => null } }],
  })
  await router.push('/projects/9/advanced/env-file')
  await router.isReady()
  const wrapper = await mountKit(EnvConfirmModal, {
    props: { hostingId: HOSTING_ID, instanceId: INSTANCE_ID, method },
    global: { plugins: [pinia, router] },
    attachTo: document.body,
  })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

const cells = (wrapper: Awaited<ReturnType<typeof mountModal>>['wrapper']) => wrapper.find('input.v-otp-input__input')

describe('EnvConfirmModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(envFileApi.confirmEnvFile).mockResolvedValue()
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  describe('code', () => {
    it('shows six cells and no password field', async () => {
      const { wrapper } = await mountModal('code')

      expect(wrapper.findAll('[data-otp-index]').length).toBe(6)
      expect(wrapper.find('[data-testid="env-confirm-identity-password"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('sends the code once after the 6th digit and tells the caller it is confirmed', async () => {
      const { wrapper } = await mountModal('code')

      await cells(wrapper).setValue('123456')
      await flushPromises()

      expect(envFileApi.confirmEnvFile).toHaveBeenCalledTimes(1)
      expect(envFileApi.confirmEnvFile).toHaveBeenCalledWith(HOSTING_ID, INSTANCE_ID, 'code', '123456')
      expect(wrapper.emitted('confirmed')).toHaveLength(1)
      wrapper.unmount()
    })

    it('does not send before the 6th digit, and keeps Confirm off until then', async () => {
      const { wrapper } = await mountModal('code')

      await cells(wrapper).setValue('12345')
      await flushPromises()

      expect(envFileApi.confirmEnvFile).not.toHaveBeenCalled()
      expect(wrapper.find('[data-testid="env-confirm-identity-submit"]').attributes('disabled')).toBeDefined()
      wrapper.unmount()
    })

    it('does not send a second request while the first is running', async () => {
      let release: () => void = () => {}
      vi.mocked(envFileApi.confirmEnvFile).mockReturnValue(new Promise<void>(resolve => {
        release = resolve
      }))
      const { wrapper } = await mountModal('code')

      await cells(wrapper).setValue('123456')
      await wrapper.findComponent({ name: 'BasicModal' }).vm.$emit('button-click', 'confirm')
      release()
      await flushPromises()

      expect(envFileApi.confirmEnvFile).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    })

    it('locks the cells while the code is sent, then empties them and puts the caret back after a wrong code', async () => {
      let refuse: (reason: unknown) => void = () => {}
      vi.mocked(envFileApi.confirmEnvFile).mockReturnValue(new Promise<void>((_resolve, reject) => {
        refuse = reject
      }))
      const { wrapper } = await mountModal('code')

      await cells(wrapper).setValue('000000')
      await flushPromises()
      expect((cells(wrapper).element as HTMLInputElement).disabled).toBe(true)

      refuse(refusal(422, { errors: { code: [CODE_ERROR] } }))
      await flushPromises()

      const input = cells(wrapper).element as HTMLInputElement
      expect(input.disabled).toBe(false)
      expect(input.value).toBe('')
      expect(document.activeElement).toBe(input)
      wrapper.unmount()
    })

    it('clears the cells and shows the backend text under them on a wrong code, with no toast', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(422, { message: 'x', errors: { code: [CODE_ERROR] } }))
      const { wrapper, alerts } = await mountModal('code')
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await cells(wrapper).setValue('000000')
      await flushPromises()

      expect(wrapper.get('[data-testid="otp-code-error"]').text()).toBe(CODE_ERROR)
      expect((cells(wrapper).element as HTMLInputElement).value).toBe('')
      expect(addAlert).not.toHaveBeenCalled()
      expect(wrapper.emitted('confirmed')).toBeUndefined()
      wrapper.unmount()
    })

    it('takes the error away when the user types again', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(422, { errors: { code: [CODE_ERROR] } }))
      const { wrapper } = await mountModal('code')

      await cells(wrapper).setValue('000000')
      await flushPromises()
      await cells(wrapper).setValue('1')
      await flushPromises()

      expect(wrapper.find('[data-testid="otp-code-error"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('shows the too-many-tries text under the cells on a 429', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(429, { message: 'Too Many Attempts.' }))
      const { wrapper, alerts } = await mountModal('code')
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await cells(wrapper).setValue('123456')
      await flushPromises()

      expect(wrapper.get('[data-testid="otp-code-error"]').text()).toBe('Too many tries. Wait a minute and try again.')
      expect(addAlert).not.toHaveBeenCalled()
      wrapper.unmount()
    })

    it('shows a toast and keeps the cells on any other failure', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(500, { message: 'Server error' }))
      const { wrapper, alerts } = await mountModal('code')
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await cells(wrapper).setValue('123456')
      await flushPromises()

      expect(addAlert).toHaveBeenCalledWith(expect.objectContaining({ success: false, errorMessage: 'Server error' }))
      expect(wrapper.find('[data-testid="otp-code-error"]').exists()).toBe(false)
      expect((cells(wrapper).element as HTMLInputElement).value).toBe('123456')
      wrapper.unmount()
    })
  })

  describe('password', () => {
    async function submitPassword (wrapper: Awaited<ReturnType<typeof mountModal>>['wrapper'], value: string) {
      await wrapper.get('[data-testid="env-confirm-identity-password"] input').setValue(value)
      await wrapper.findComponent({ name: 'BasicModal' }).vm.$emit('button-click', 'confirm')
      await flushPromises()
    }

    it('sends the password and tells the caller it is confirmed', async () => {
      const { wrapper } = await mountModal('password')

      await submitPassword(wrapper, 'fake-password')

      expect(envFileApi.confirmEnvFile).toHaveBeenCalledWith(HOSTING_ID, INSTANCE_ID, 'password', 'fake-password')
      expect(wrapper.emitted('confirmed')).toHaveLength(1)
      wrapper.unmount()
    })

    it('shows a wrong password under the field, with no toast', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(422, { errors: { password: ['The password is not correct.'] } }))
      const { wrapper, alerts } = await mountModal('password')
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await submitPassword(wrapper, 'wrong')

      expect(wrapper.get('[data-testid="env-confirm-identity-password"]').text()).toContain('The password is not correct.')
      expect(addAlert).not.toHaveBeenCalled()
      wrapper.unmount()
    })

    it('shows too many tries under the field on a 429', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(429, { message: 'Too Many Attempts.' }))
      const { wrapper, alerts } = await mountModal('password')
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await submitPassword(wrapper, 'x')

      expect(wrapper.get('[data-testid="env-confirm-identity-password"]').text()).toContain('Too many tries. Wait a minute and try again.')
      expect(addAlert).not.toHaveBeenCalled()
      wrapper.unmount()
    })

    it('shows a toast on any other failure', async () => {
      vi.mocked(envFileApi.confirmEnvFile).mockRejectedValue(refusal(500, { message: 'Server error' }))
      const { wrapper, alerts } = await mountModal('password')
      const addAlert = vi.spyOn(alerts, 'addAlert')

      await submitPassword(wrapper, 'x')

      expect(addAlert).toHaveBeenCalledWith(expect.objectContaining({ success: false, errorMessage: 'Server error' }))
      wrapper.unmount()
    })
  })
})

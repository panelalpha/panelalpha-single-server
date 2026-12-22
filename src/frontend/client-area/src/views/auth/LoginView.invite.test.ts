import type * as SessionApi from '@/shared/session/session.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { routes } from '@/app/router'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { acceptInvitation } from '@/shared/session/session.api'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import LoginView from './LoginView.vue'

vi.mock('./login/recaptcha', () => ({
  executeRecaptcha: vi.fn().mockResolvedValue(null),
  hideRecaptchaBadge: vi.fn(),
  loadRecaptchaScript: vi.fn().mockResolvedValue(undefined),
}))

vi.mock('@/shared/session/session.api', async importOriginal => ({
  ...await importOriginal<typeof SessionApi>(),
  acceptInvitation: vi.fn(),
}))

// An invitation opened while signed out lands on `/login?invite_token=…`; the accept runs after the sign-in.
describe('LoginView invitation opened while signed out', () => {
  const invalid = 'heading.acceptInvitePage.error.info'
  const refused = { response: { status: 422, data: { message: 'Invalid request' } } }

  async function mountLogin (path: string) {
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSessionStore()
    session.home = { app: {} } as never
    vi.spyOn(session, 'ensureHome').mockResolvedValue(undefined as never)
    vi.spyOn(session, 'remoteAuthCheck').mockResolvedValue(false)
    const login = vi.spyOn(session, 'login')

    const router = createRouter({ history: createMemoryHistory(), routes })
    await router.push(path)
    await router.isReady()
    const wrapper = await mountKit(LoginView, { global: { plugins: [pinia, router] } })
    await flushPromises()
    return { wrapper, login }
  }

  async function signIn (path: string) {
    const mounted = await mountLogin(path)
    mounted.login.mockResolvedValueOnce({ app: {}, user: { email: 'other@example.com' } } as never)
    await mounted.wrapper.get('[data-testid="auth-field-email"] input').setValue('other@example.com')
    await mounted.wrapper.get('form').trigger('submit')
    await flushPromises()
    return mounted
  }

  afterEach(() => {
    vi.mocked(acceptInvitation).mockReset()
  })

  it('says the invitation is invalid when the panel refuses it after the sign-in', async () => {
    vi.mocked(acceptInvitation).mockRejectedValueOnce(refused)
    const { wrapper } = await signIn('/login?invite_token=tok-1')

    expect(acceptInvitation).toHaveBeenCalledExactlyOnceWith('tok-1')
    expect(useAlertsStore().activeAlerts).toEqual([
      expect.objectContaining({ success: false, errorMessage: invalid, sticky: true }),
    ])
    wrapper.unmount()
  })

  it('says the same after a 2FA sign-in', async () => {
    vi.mocked(acceptInvitation).mockRejectedValueOnce(refused)
    const { wrapper, login } = await mountLogin('/login?invite_token=tok-2')
    login.mockResolvedValueOnce({ two_factor: true } as never)
    await wrapper.get('[data-testid="auth-field-email"] input').setValue('other@example.com')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    vi.spyOn(useSessionStore(), 'completeTwoFactor').mockResolvedValue({ app: {} } as never)
    const code = wrapper.get('[data-testid="auth-field-code"] input')
    await code.setValue('123456')
    await code.trigger('keydown', { key: 'Enter' })
    await flushPromises()

    expect(acceptInvitation).toHaveBeenCalledExactlyOnceWith('tok-2')
    expect(useAlertsStore().activeAlerts).toEqual([
      expect.objectContaining({ success: false, errorMessage: invalid }),
    ])
    wrapper.unmount()
  })

  it('shows nothing when the invitation is accepted, or when there is none', async () => {
    vi.mocked(acceptInvitation).mockResolvedValueOnce({} as never)
    const accepted = await signIn('/login?invite_token=tok-3')
    expect(acceptInvitation).toHaveBeenCalledExactlyOnceWith('tok-3')
    expect(useAlertsStore().activeAlerts).toEqual([])
    accepted.wrapper.unmount()

    const plain = await signIn('/login')
    expect(acceptInvitation).toHaveBeenCalledOnce()
    expect(useAlertsStore().activeAlerts).toEqual([])
    plain.wrapper.unmount()
  })
})

import type { AppCredentials, AppCredentialsPointer } from '@/entities/project/app-credentials.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { revealAppCredentials } from '@/entities/project/app-credentials.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import FormHelpIcon from '@/shared/ui/form/FormHelpIcon.vue'
import { mountKit } from '@/test/mount-kit'
import AppAccessDetails from './AppAccessDetails.vue'

vi.mock('@/entities/project/app-credentials.api', () => ({
  revealAppCredentials: vi.fn(),
}))

const reveal = vi.mocked(revealAppCredentials)

const pointer: AppCredentialsPointer = {
  available: true,
  login_url: 'https://notes.example.com/.dashboard/login',
  fields: [{ kind: 'username' }, { kind: 'password' }],
  revealable: true,
}

function credentials (overrides: Partial<AppCredentials> = {}): AppCredentials {
  return {
    available: true,
    login_url: 'https://notes.example.com/.dashboard/login',
    created_at: null,
    fields: [
      { kind: 'username', name: 'PA_SB_ADMIN_USER', value: 'admin' },
      { kind: 'password', name: 'PA_SB_ADMIN_PASSWORD', value: 's3cret-Value' },
    ],
    note: null,
    ...overrides,
  }
}

async function mountDetails (props: { autoload?: boolean } = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(AppAccessDetails, { props: { instanceId: 7, pointer, ...props }, global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

type Details = Awaited<ReturnType<typeof mountDetails>>
const input = (wrapper: Details, kind: string) => wrapper.get(`[data-testid="app-access-details-${kind}-value"] input`).element as HTMLInputElement
const value = (wrapper: Details, kind: string) => input(wrapper, kind).value

describe('AppAccessDetails', () => {
  const writeText = vi.fn()

  beforeEach(() => {
    vi.resetAllMocks()
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    writeText.mockResolvedValue(undefined)
  })

  afterEach(() => {
    Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('shows empty fields and asks for nothing until the user reveals them', async () => {
    const wrapper = await mountDetails()

    expect(value(wrapper, 'username')).toBe('')
    expect(value(wrapper, 'password')).toBe('')
    expect(wrapper.find('[data-testid="app-access-details-password-copy"]').exists()).toBe(false)
    expect(reveal).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('reveals the username, keeps the password masked with no toggle, and copies both', async () => {
    reveal.mockResolvedValue(credentials())
    const wrapper = await mountDetails()

    await wrapper.get('[data-testid="app-access-details-reveal"]').trigger('click')
    await flushPromises()

    expect(reveal).toHaveBeenCalledWith(7)
    expect(value(wrapper, 'username')).toBe('admin')
    expect(input(wrapper, 'password').type).toBe('password')
    expect(wrapper.find('[data-testid="app-access-details-password-toggle"]').exists()).toBe(false)

    await wrapper.get('[data-testid="app-access-details-password-copy"]').trigger('click')
    await flushPromises()
    expect(writeText).toHaveBeenCalledWith('s3cret-Value')
    await wrapper.get('[data-testid="app-access-details-username-copy"]').trigger('click')
    await flushPromises()
    expect(writeText).toHaveBeenCalledWith('admin')
    wrapper.unmount()
  })

  it('shows a help icon on the login and the password labels, with the matching texts', async () => {
    const wrapper = await mountDetails()
    const help = (kind: string) => wrapper.findComponent(`[data-testid="app-access-details-${kind}"]`).findComponent(FormHelpIcon)

    expect(help('username').props('text')).toBe('heading.instance.accessDetails.loginInfo')
    expect(help('password').props('text')).toBe('heading.instance.accessDetails.info')
    wrapper.unmount()
  })

  it('shows the login help on an email field too', async () => {
    const wrapper = await mountKit(AppAccessDetails, {
      props: { instanceId: 7, pointer: { ...pointer, fields: [{ kind: 'email' }] } },
      global: { plugins: [createPinia()] },
    })
    await flushPromises()

    expect(wrapper.findComponent(FormHelpIcon).props('text')).toBe('heading.instance.accessDetails.loginInfo')
    wrapper.unmount()
  })

  it('shows no login page field', async () => {
    const wrapper = await mountDetails()

    expect(wrapper.find('[data-testid="app-access-details-login"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('reads the values once with autoload and offers a new read only after a failed one', async () => {
    reveal.mockRejectedValueOnce({ response: { status: 500, data: { message: 'Engine unreachable.' } } })
    const wrapper = await mountDetails({ autoload: true })

    expect(reveal).toHaveBeenCalledTimes(1)
    expect(value(wrapper, 'username')).toBe('')

    reveal.mockResolvedValueOnce(credentials())
    await wrapper.get('[data-testid="app-access-details-reveal"]').trigger('click')
    await flushPromises()

    expect(reveal).toHaveBeenCalledTimes(2)
    expect(value(wrapper, 'username')).toBe('admin')
    expect(wrapper.find('[data-testid="app-access-details-reveal"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the note of a left-out password', async () => {
    reveal.mockResolvedValue(credentials({
      fields: [{ kind: 'username', name: 'PA_SB_ADMIN_USER', value: 'admin' }],
      note: 'Use the password you set on the first visit.',
    }))
    const wrapper = await mountDetails({ autoload: true })

    expect(reveal).toHaveBeenCalledTimes(1)
    expect(wrapper.find('[data-testid="app-access-details-password"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="app-access-details-note"]').text()).toBe('Use the password you set on the first visit.')
    wrapper.unmount()
  })

  it('says so when the app has no login any more', async () => {
    reveal.mockResolvedValue(credentials({ available: false, fields: [], login_url: null }))
    const wrapper = await mountDetails({ autoload: true })

    expect(wrapper.get('[data-testid="app-access-details-unavailable"]').text()).toBe('heading.instance.accessDetails.unavailable')
    expect(wrapper.find('[data-testid="app-access-details-username"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the refusal (a share without the privilege, a demo panel) as an alert', async () => {
    reveal.mockRejectedValue({ response: { status: 403, data: { message: 'Not available in the demo.' } } })
    const wrapper = await mountDetails()
    const alerts = useAlertsStore()
    const addAlert = vi.spyOn(alerts, 'addAlert')

    await wrapper.get('[data-testid="app-access-details-reveal"]').trigger('click')
    await flushPromises()

    expect(addAlert).toHaveBeenCalledWith(expect.objectContaining({ success: false }))
    expect(value(wrapper, 'username')).toBe('')
    wrapper.unmount()
  })
})

import { flushPromises } from '@vue/test-utils'
import i18next from 'i18next'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { testWordpressConnection } from '@/views/onboarding/onboarding.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import OnboardingImportSimpleMethodModal from './OnboardingImportSimpleMethodModal.vue'

vi.mock('@/views/onboarding/onboarding.api')
vi.mock('@/shared/realtime/echo-client', () => ({ echoClient: { connection: null } }))

let host: HTMLDivElement | undefined

afterEach(() => {
  host?.remove()
  host = undefined
  document.body.innerHTML = ''
})

// The old site's wp-admin login is the only method: the Engine installs PanelAlpha Migrator there itself, so the modal has no
// manual plugin panel, no plugin links and no address-with-token field.
describe('OnboardingImportSimpleMethodModal admin login only', () => {
  const MODAL = '[data-testid="onboarding-import-simple-modal"]'

  it('shows the admin login fields and nothing to install by hand', async () => {
    host = document.createElement('div')
    document.body.append(host)
    const wrapper = await mountKit(OnboardingImportSimpleMethodModal, {
      props: { isOpen: false, importUrl: 'https://old-site.example.com' },
      attachTo: host,
      global: { plugins: [createPinia()] },
    })
    await wrapper.setProps({ isOpen: true })
    await flushPromises()

    const login = document.querySelector(`${MODAL} [data-testid="import-admin-login"]`)
    expect(login?.textContent).toContain('adminLoginDetails.title')
    expect(document.querySelectorAll(`${MODAL} input`)).toHaveLength(3)
    expect(document.querySelector<HTMLInputElement>(`${MODAL} input`)?.value).toBe('https://old-site.example.com/wp-login.php')
    expect(document.querySelectorAll(`${MODAL} .v-expansion-panel`)).toHaveLength(0)
    expect(document.querySelectorAll(`${MODAL} a`)).toHaveLength(0)
    expect(document.querySelector(MODAL)?.textContent).not.toContain('installPluginManually')
    wrapper.unmount()
  })
})

// An unsuccessful connection test answers 200 with `success: false`; the wizard stays on the login step.
describe('OnboardingImportSimpleMethodModal connection answers', () => {
  const MODAL = '[data-testid="onboarding-import-simple-modal"]'

  /** The alert's copy from the English bundle (`message.alert.failed|warning` carry the answer's sentence). */
  async function withAlertCopy (run: () => Promise<void>): Promise<void> {
    i18next.addResourceBundle('en', 'translation', {
      message: { alert: { failed: 'Failed: {message}', warning: 'Warning: {message}' } },
      notification: { connectionFailed: 'Connection failed.' },
    }, true, true)
    try {
      await run()
    } finally {
      i18next.removeResourceBundle('en', 'translation')
      i18next.addResourceBundle('en', 'translation', {})
    }
  }

  async function submitAnswer (answer: Record<string, unknown>, singleServer = false) {
    vi.mocked(testWordpressConnection).mockResolvedValue(answer)
    host = document.createElement('div')
    document.body.append(host)
    const pinia = createPinia()
    if (singleServer) {
      setActivePinia(pinia)
      useSessionStore().hydrateHome({ app: { ...editionApp('single-server-pro'), single_server: { active: true } }, user: {} } as never)
    }
    const wrapper = await mountKit(OnboardingImportSimpleMethodModal, {
      props: { isOpen: false, importUrl: 'https://old-site.example.com' },
      attachTo: host,
      global: { plugins: [pinia] },
    })
    await wrapper.setProps({ isOpen: true })
    await flushPromises()
    const inputs = [...document.querySelectorAll<HTMLInputElement>(`${MODAL} input`)]
    for (const [index, value] of [[1, 'fx27admin'], [2, 'Fx27-Wp193-Pass!']] as const) {
      inputs[index].value = value
      inputs[index].dispatchEvent(new Event('input'))
    }
    await flushPromises()
    const next = [...document.querySelectorAll<HTMLElement>(`${MODAL} button`)].find(button => button.textContent?.includes('button.continue'))
    next?.click()
    await flushPromises()
    return wrapper
  }

  const messages = (variant: 'error' | 'warning') => [...document.querySelectorAll(`${MODAL} .app-message--${variant}`)]
    .map(element => (element.textContent ?? '').replace(/\s+/g, ' ').trim())

  it('shows the answer that the source domain is taken and keeps the login step open', async () => {
    await withAlertCopy(async () => {
      const wrapper = await submitAnswer({
        success: false,
        error_type: 'error',
        message: 'This site\'s domain is already used by a project on this server.',
        import_details: { url: 'https://old-site.example.com' },
      })
      await flushPromises()

      expect(messages('error')).toEqual(['Failed: This site\'s domain is already used by a project on this server.'])
      expect(wrapper.emitted('import-instance')).toBeUndefined()
      expect(document.querySelectorAll(`${MODAL} input`)).toHaveLength(3)
      wrapper.unmount()
    })
  })

  it('says the answer in project wording on single server, where the panel\'s HTTP errors are rebranded', async () => {
    await withAlertCopy(async () => {
      const wrapper = await submitAnswer({
        success: false,
        error_type: 'error',
        message: 'Cannot generate subdomain for imported instance',
        import_details: {},
      }, true)
      await flushPromises()

      expect(messages('error')).toEqual(['Failed: Cannot generate subdomain for imported project'])
      wrapper.unmount()
    })
  })

  it('says the connection failed when an error answer carries no sentence', async () => {
    await withAlertCopy(async () => {
      const wrapper = await submitAnswer({ success: false, error_type: 'error', message: '', import_details: {} })
      await flushPromises()

      expect(messages('error')).toEqual(['Failed: Connection failed.'])
      expect(wrapper.emitted('import-instance')).toBeUndefined()
      wrapper.unmount()
    })
  })

  it('says the connection failed when a warning answer carries a blank sentence', async () => {
    await withAlertCopy(async () => {
      const wrapper = await submitAnswer({ success: false, error_type: 'warning', message: ' '.repeat(3), import_details: {} })
      await flushPromises()

      expect(messages('warning')).toEqual(['Warning: Connection failed.'])
      wrapper.unmount()
    })
  })

  it('shows an older panel\'s connection error as an error and keeps the login fields', async () => {
    await withAlertCopy(async () => {
      const wrapper = await submitAnswer({
        success: false,
        error_type: 'connection_error',
        message: 'Using your WordPress admin credentials will not work.',
        import_details: {},
      })
      await flushPromises()

      expect(messages('error')).toEqual(['Failed: Using your WordPress admin credentials will not work.'])
      expect(document.querySelectorAll(`${MODAL} input`)).toHaveLength(3)
      wrapper.unmount()
    })
  })

  it('says in its own words that the old site still runs the old wordpress-migrator', async () => {
    await withAlertCopy(async () => {
      const wrapper = await submitAnswer({
        success: false,
        error_type: 'error',
        reason: 'plugin_outdated',
        message: 'The panel sentence.',
        import_details: {},
      })
      await flushPromises()

      expect(messages('error')).toEqual(['Failed: heading.onboarding.simpleImportMethod.pluginOutdated'])
      expect(wrapper.emitted('import-instance')).toBeUndefined()
      wrapper.unmount()
    })
  })

  it('tests with the admin login and hands the details on with the typed password', async () => {
    const wrapper = await submitAnswer({
      success: true,
      import_details: { url: 'https://old-site.example.com', using_admin_login_credentials: true, username: 'fx27admin' },
    })
    await flushPromises()

    expect(testWordpressConnection).toHaveBeenLastCalledWith(expect.objectContaining({
      type: 'plugin',
      username: 'fx27admin',
      password: 'Fx27-Wp193-Pass!',
      using_admin_login_credentials: true,
    }))
    expect(vi.mocked(testWordpressConnection).mock.lastCall?.[0]).not.toHaveProperty('source_token')
    expect(wrapper.emitted('import-instance')?.[0]).toEqual([{
      url: 'https://old-site.example.com',
      using_admin_login_credentials: true,
      username: 'fx27admin',
      password: 'Fx27-Wp193-Pass!',
    }])
    wrapper.unmount()
  })
})

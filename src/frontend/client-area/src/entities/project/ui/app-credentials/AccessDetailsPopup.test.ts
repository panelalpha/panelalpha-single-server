import type { AppCredentialsPointer } from '@/entities/project/app-credentials.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import { dismissAppCredentials, revealAppCredentials } from '@/entities/project/app-credentials.api'
import { mountKit } from '@/test/mount-kit'
import AccessDetailsPopup from './AccessDetailsPopup.vue'

vi.mock('@/entities/project/app-credentials.api', () => ({
  revealAppCredentials: vi.fn(),
  dismissAppCredentials: vi.fn(),
}))

const pointer: AppCredentialsPointer = {
  available: true,
  login_url: 'https://notes.example.com/.dashboard/login',
  fields: [{ kind: 'username' }, { kind: 'password' }],
  revealable: true,
}

const project = { id: 7, url: 'https://notes.example.com', domain: 'notes.example.com', appCredentials: pointer }

const byTestId = (id: string) => document.querySelector<HTMLElement>(`[data-testid="${CSS.escape(id)}"]`)

async function click (id: string): Promise<void> {
  byTestId(id)!.click()
  await flushPromises()
}

async function mountPopup () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(AccessDetailsPopup, { global: { plugins: [pinia] } })
  return { wrapper, popup: useAccessDetailsPopupStore() }
}

async function show (popup: ReturnType<typeof useAccessDetailsPopupStore>, preview = vi.fn()) {
  popup.openProject(project, preview)
  await flushPromises()
  return preview
}

describe('AccessDetailsPopup', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    document.body.innerHTML = ''
    vi.mocked(revealAppCredentials).mockResolvedValue({
      available: true,
      login_url: 'https://notes.example.com/.dashboard/login',
      created_at: null,
      fields: [
        { kind: 'username', name: 'PA_SB_ADMIN_USER', value: 'admin' },
        { kind: 'password', name: 'PA_SB_ADMIN_PASSWORD', value: 's3cret-Value' },
      ],
      note: null,
    })
    vi.mocked(dismissAppCredentials).mockResolvedValue()
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('stays closed and reads nothing until a project is opened', async () => {
    const { wrapper } = await mountPopup()
    await flushPromises()

    expect(byTestId('access-details-popup-title')).toBeNull()
    expect(revealAppCredentials).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('reads the login as it opens, keeps the password masked and shows no login page', async () => {
    const { wrapper, popup } = await mountPopup()
    await show(popup)

    expect(byTestId('access-details-popup-title')!.textContent).toContain('heading.instance.accessDetails.title')
    expect(revealAppCredentials).toHaveBeenCalledExactlyOnceWith(7)
    expect(document.querySelector<HTMLInputElement>('[data-testid="app-access-details-username-value"] input')!.value).toBe('admin')
    expect(document.querySelector<HTMLInputElement>('[data-testid="app-access-details-password-value"] input')!.type).toBe('password')
    expect(byTestId('app-access-details-login')).toBeNull()
    wrapper.unmount()
  })

  it('shows "Open Project" first and "Close" under it', async () => {
    const { wrapper, popup } = await mountPopup()
    await show(popup)

    const open = byTestId('access-details-popup-open')!
    const close = byTestId('access-details-popup-cancel')!
    expect(open.textContent).toContain('button.openProject')
    expect(close.textContent).toContain('button.close')
    expect(open.compareDocumentPosition(close) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    wrapper.unmount()
  })

  it('"Open Project" goes on with the click, closes the popup and records nothing without the box', async () => {
    const { wrapper, popup } = await mountPopup()
    const preview = await show(popup)

    await click('access-details-popup-open')

    expect(preview).toHaveBeenCalledTimes(1)
    expect(popup.open).toBe(false)
    expect(dismissAppCredentials).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('"Open Project" with the box ticked records it, goes on with the click and closes', async () => {
    const { wrapper, popup } = await mountPopup()
    const preview = await show(popup)

    document.querySelector<HTMLInputElement>('[data-testid="access-details-popup-dont-show"] input')!.click()
    await flushPromises()
    await click('access-details-popup-open')

    expect(preview).toHaveBeenCalledTimes(1)
    expect(popup.open).toBe(false)
    expect(dismissAppCredentials).toHaveBeenCalledExactlyOnceWith(7)
    expect(popup.offered(project)).toBeNull()
    wrapper.unmount()
  })

  it('"Close" closes without opening the project and records nothing without the box', async () => {
    const { wrapper, popup } = await mountPopup()
    const preview = await show(popup)

    await click('access-details-popup-cancel')

    expect(popup.open).toBe(false)
    expect(preview).not.toHaveBeenCalled()
    expect(dismissAppCredentials).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('"Close" records a ticked "Do not show again" without opening the project', async () => {
    const { wrapper, popup } = await mountPopup()
    const preview = await show(popup)

    document.querySelector<HTMLInputElement>('[data-testid="access-details-popup-dont-show"] input')!.click()
    await flushPromises()
    await click('access-details-popup-cancel')

    expect(popup.open).toBe(false)
    expect(preview).not.toHaveBeenCalled()
    expect(dismissAppCredentials).toHaveBeenCalledExactlyOnceWith(7)
    wrapper.unmount()
  })

  it('closing by the X records a ticked "Do not show again" without opening the project', async () => {
    const { wrapper, popup } = await mountPopup()
    const preview = await show(popup)

    const box = document.querySelector<HTMLInputElement>('[data-testid="access-details-popup-dont-show"] input')!
    box.click()
    await flushPromises()

    await click('access-details-popup-close')

    expect(preview).not.toHaveBeenCalled()
    expect(dismissAppCredentials).toHaveBeenCalledExactlyOnceWith(7)
    expect(popup.offered(project)).toBeNull()
    wrapper.unmount()
  })

  it('starts every showing with the box clear and reads the login again', async () => {
    const { wrapper, popup } = await mountPopup()
    await show(popup)
    document.querySelector<HTMLInputElement>('[data-testid="access-details-popup-dont-show"] input')!.click()
    await flushPromises()
    expect(document.querySelector<HTMLInputElement>('[data-testid="access-details-popup-dont-show"] input')!.checked).toBe(true)
    popup.close(false)
    await flushPromises()

    await show(popup)

    expect(document.querySelector<HTMLInputElement>('[data-testid="access-details-popup-dont-show"] input')!.checked).toBe(false)
    expect(revealAppCredentials).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('always shows the "Do not show again" box', async () => {
    const { wrapper, popup } = await mountPopup()
    await show(popup)

    expect(byTestId('access-details-popup-dont-show')).not.toBeNull()
    expect(byTestId('access-details-popup-open')).not.toBeNull()
    wrapper.unmount()
  })
})

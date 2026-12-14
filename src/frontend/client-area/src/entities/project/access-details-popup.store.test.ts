import type { AppCredentialsPointer } from '@/entities/project/app-credentials.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import { dismissAppCredentials } from '@/entities/project/app-credentials.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'

vi.mock('@/entities/project/app-credentials.api', () => ({
  dismissAppCredentials: vi.fn(),
}))

const pointer: AppCredentialsPointer = {
  available: true,
  login_url: 'https://notes.example.com/.dashboard/login',
  fields: [{ kind: 'username' }, { kind: 'password' }],
  revealable: true,
}

const withLogin = { id: 7, url: 'https://notes.example.com', domain: 'notes.example.com', appCredentials: pointer }
const withoutLogin = { ...withLogin, appCredentials: null }
const onlineSite = { ...withLogin, url: 'https://notes.panelalpha.online', domain: 'notes.panelalpha.online' }

/** A plain left click on `<a href target>`, as the entry points' address links get it. */
function linkClick (href: string, target = '', init: MouseEventInit = {}): MouseEvent {
  const link = document.createElement('a')
  link.href = href
  if (target) {
    link.target = target
  }
  const event = new MouseEvent('click', { cancelable: true, ...init })
  Object.defineProperty(event, 'currentTarget', { value: link })
  return event
}

describe('useAccessDetailsPopupStore', () => {
  let open: ReturnType<typeof vi.fn>

  beforeEach(() => {
    vi.resetAllMocks()
    setActivePinia(createPinia())
    open = vi.fn()
    vi.stubGlobal('open', open)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('opens a project without a login as before, with no popup', () => {
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject({ ...onlineSite, appCredentials: null }, preview)
    expect(open).toHaveBeenCalledWith('https://notes.panelalpha.online', '_blank', 'noopener,noreferrer')

    popup.openProject(withoutLogin, preview)
    expect(preview).toHaveBeenCalledTimes(1)
    expect(popup.open).toBe(false)
  })

  it('shows the popup first, and "Open Project" closes it and goes on with the click (the new tab or the preview)', () => {
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject(onlineSite, preview)
    expect(popup.open).toBe(true)
    expect(popup.target).toEqual({ instanceId: 7, pointer })
    expect(open).not.toHaveBeenCalled()

    popup.proceed()
    expect(popup.open).toBe(false)
    expect(open).toHaveBeenCalledTimes(1)
    expect(open).toHaveBeenCalledWith('https://notes.panelalpha.online', '_blank', 'noopener,noreferrer')

    popup.openProject(withLogin, preview)
    expect(preview).not.toHaveBeenCalled()
    popup.proceed()
    expect(popup.open).toBe(false)
    expect(preview).toHaveBeenCalledTimes(1)
    expect(dismissAppCredentials).not.toHaveBeenCalled()
  })

  it('"Open Project" with the box ticked saves the dismissal, runs the click once and never shows the popup again', async () => {
    vi.mocked(dismissAppCredentials).mockResolvedValue()
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject(withLogin, preview)
    popup.proceed(true)
    await flushPromises()

    expect(popup.open).toBe(false)
    expect(dismissAppCredentials).toHaveBeenCalledExactlyOnceWith(7)
    expect(preview).toHaveBeenCalledTimes(1)

    popup.openProject(withLogin, preview)
    expect(popup.open).toBe(false)
    expect(preview).toHaveBeenCalledTimes(2)
  })

  it('a second "Open Project" click after the popup closed saves nothing again and runs nothing again', async () => {
    vi.mocked(dismissAppCredentials).mockResolvedValue()
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject(withLogin, preview)
    popup.proceed(true)
    popup.proceed(true)
    await flushPromises()

    expect(dismissAppCredentials).toHaveBeenCalledExactlyOnceWith(7)
    expect(preview).toHaveBeenCalledTimes(1)
  })

  it('"Open Project" with the box clear saves nothing and shows the popup again next time', async () => {
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject(withLogin, preview)
    popup.proceed(false)
    await flushPromises()

    expect(preview).toHaveBeenCalledTimes(1)
    expect(dismissAppCredentials).not.toHaveBeenCalled()

    popup.openProject(withLogin, preview)
    expect(popup.open).toBe(true)
    expect(preview).toHaveBeenCalledTimes(1)
  })

  it('closing opens nothing', () => {
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject(withLogin, preview)
    popup.close(false)

    expect(preview).not.toHaveBeenCalled()
    expect(open).not.toHaveBeenCalled()
  })

  it('shows no popup for a panelalpha.online project without an address (nothing would open)', () => {
    const popup = useAccessDetailsPopupStore()

    popup.openProject({ ...onlineSite, url: null }, vi.fn())
    expect(popup.open).toBe(false)
  })

  it('records "Do not show again" when the popup closes, and never shows the popup for that project again', async () => {
    vi.mocked(dismissAppCredentials).mockResolvedValue()
    const popup = useAccessDetailsPopupStore()
    const preview = vi.fn()

    popup.openProject(withLogin, preview)
    popup.close(true)
    await flushPromises()
    expect(dismissAppCredentials).toHaveBeenCalledWith(7)

    popup.openProject(withLogin, preview)
    expect(popup.open).toBe(false)
    expect(preview).toHaveBeenCalledTimes(1)
    expect(popup.offered(withLogin)).toBeNull()
    expect(popup.offered({ ...withLogin, id: 8 })).toEqual(pointer)
  })

  it('offers the popup again when the panel did not record the dismissal', async () => {
    vi.mocked(dismissAppCredentials).mockRejectedValue({ response: { status: 500, data: { message: 'Server error.' } } })
    const popup = useAccessDetailsPopupStore()
    const addAlert = vi.spyOn(useAlertsStore(), 'addAlert')

    popup.openProject(withLogin, vi.fn())
    popup.proceed(true)
    await flushPromises()

    expect(addAlert).toHaveBeenCalledWith(expect.objectContaining({ success: false }))
    expect(popup.offered(withLogin)).toEqual(pointer)
  })

  it('leaves an address click alone without a popup', () => {
    const popup = useAccessDetailsPopupStore()
    const event = linkClick('https://notes.example.com/', '_blank')

    popup.interceptLink(event, withoutLogin)

    expect(event.defaultPrevented).toBe(false)
    expect(popup.open).toBe(false)
  })

  it('holds an address click for the popup and opens the link in a new tab from it', () => {
    const popup = useAccessDetailsPopupStore()

    const click = linkClick('https://notes.example.com/')
    popup.interceptLink(click, withLogin)
    expect(click.defaultPrevented).toBe(true)
    expect(popup.open).toBe(true)
    expect(open).not.toHaveBeenCalled()

    popup.proceed()
    expect(open).toHaveBeenCalledExactlyOnceWith('https://notes.example.com/', '_blank', 'noopener,noreferrer')
    expect(popup.open).toBe(false)
  })

  it('reads the values afresh on every showing and drops them once closed', () => {
    const popup = useAccessDetailsPopupStore()

    popup.openProject(withLogin, vi.fn())
    const first = popup.showing
    popup.close(false)
    popup.clear()
    expect(popup.target).toBeNull()

    popup.openProject(withLogin, vi.fn())
    expect(popup.showing).toBe(first + 1)
  })
})

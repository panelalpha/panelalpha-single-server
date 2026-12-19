import type { RawInstance } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import i18next from 'i18next'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import * as api from '@/entities/project/instance-actions.api'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import CreateStagingModal from './CreateStagingModal.vue'

const translationCalls: Array<{ key: string, options?: Record<string, unknown> }> = []

/** The kit's `t` returns the key, so a `{{domain}}` in the copy is proven by the call and its parameter. */
function recordTranslations (): void {
  const fixedT = i18next.getFixedT.bind(i18next)
  vi.spyOn(i18next, 'getFixedT').mockImplementation(((...args: unknown[]) => {
    const translate = fixedT(...(args as [never])) as unknown as (key: string, options?: Record<string, unknown>) => string
    return (key: string, options?: Record<string, unknown>) => {
      translationCalls.push({ key, options })
      return translate(key, options)
    }
  }) as never)
}

/** The parameters of the last call for a key (the rendered text of the kit is the key itself). */
function lastTranslationOptions (key: string): Record<string, unknown> | undefined {
  return translationCalls.findLast(call => call.key === key)?.options
}

/** The subdomain text input inside the dialog's domain field. */
function subdomainInput (): HTMLInputElement {
  return bodyQuery('[data-testid="staging-domain"] input') as HTMLInputElement
}

async function typeSubdomain (value: string): Promise<void> {
  const input = subdomainInput()
  input.value = value
  input.dispatchEvent(new Event('input'))
  await flushPromises()
}

vi.mock('@/entities/project/instance-actions.api', async importOriginal => {
  const actual: typeof api = await importOriginal()
  return { ...actual, getStagingDiskUsage: vi.fn(), createStaging: vi.fn(), retryStaging: vi.fn() }
})

const MB = 1024 ** 2

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    service_status: 'active',
    status: 'active',
    created_at: '2026-01-01T00:00:00.000Z',
    async_status: { installation: 'finished' },
    labels: [],
    privileges: [],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    plan_settings: { domain_for_staging: { type: 'same_domain' } },
    ...overrides,
  }
}

const bodyQuery = (selector: string) => document.body.querySelector<HTMLElement>(selector)

async function mountModal () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const host = document.createElement('div')
  document.body.append(host)
  return mountKit(CreateStagingModal, { global: { plugins: [pinia] }, attachTo: host })
}

type Wrapper = Awaited<ReturnType<typeof mountModal>>

async function openModal (wrapper: Wrapper, overrides: Partial<RawInstance> = {}, retryId?: number, retryDomain?: string) {
  const instance = toInstanceResource(raw(overrides))
  const retry = retryId === undefined ? null : { id: retryId, domain: retryDomain }
  ;(wrapper.vm as unknown as { open: (i: typeof instance, retry: { id: number, domain?: string } | null) => void }).open(instance, retry)
  await flushPromises()
  return instance
}

const ROOMY = { account_usage: 0, account_limit: 10_240 * MB, wordpress_dir_usage: 500 * MB, uploads_dir_usage: 300 * MB, wordpress_db_usage: 50 * MB }

describe('CreateStagingModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    translationCalls.length = 0
    vi.mocked(api.getStagingDiskUsage).mockResolvedValue(ROOMY)
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('loads the disk usage and shows the three rows', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper)

    expect(api.getStagingDiskUsage).toHaveBeenCalledWith(7)
    expect(bodyQuery('[data-testid="staging-disk"]')!.querySelectorAll('li')).toHaveLength(3)
    wrapper.unmount()
  })

  it('says why the disk usage could not be read instead of showing 0 B and Unlimited', async () => {
    vi.mocked(api.getStagingDiskUsage).mockRejectedValue({
      response: { status: 503, data: { message: 'The server did not answer in time. Please try again in a moment.' } },
    })
    const wrapper = await mountModal()
    await openModal(wrapper)

    const disk = bodyQuery('[data-testid="staging-disk"]')!
    expect(disk.querySelector('[data-testid="staging-disk-error"]')?.textContent?.trim())
      .toBe('The server did not answer in time. Please try again in a moment.')
    expect(disk.querySelectorAll('li')).toHaveLength(0)
    expect(disk.textContent).not.toContain('heading.instance.modal.createStaging.unlimited')
    wrapper.unmount()
  })

  it('asks for the name only and shows the address the name builds', async () => {
    recordTranslations()
    const wrapper = await mountModal()
    await openModal(wrapper)

    const text = bodyQuery('[data-testid="staging-modal"]')!.textContent
    expect(text).toContain('form.label.subdomain')
    expect(text).not.toContain('form.label.domain')
    expect(text).toContain('heading.instance.modal.createStaging.addressHint')
    expect(lastTranslationOptions('heading.instance.modal.createStaging.addressHint')).toEqual({ domain: 'staging.acme.example.com' })

    await typeSubdomain('demo')
    expect(lastTranslationOptions('heading.instance.modal.createStaging.addressHint')).toEqual({ domain: 'demo.acme.example.com' })
    wrapper.unmount()
  })

  it('refuses a dotted name, which would double the project\'s domain, and sends nothing', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper)

    await typeSubdomain('staging.example.com')
    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.createStaging).not.toHaveBeenCalled()
    expect(bodyQuery('[data-testid="staging-domain-error"]')!.textContent).toContain('form.validation.singleName')
    expect(bodyQuery('[data-testid="staging-address"]')).toBeNull()
    expect(wrapper.emitted('created')).toBeUndefined()

    await typeSubdomain('staging')
    expect(bodyQuery('[data-testid="staging-domain-error"]')).toBeNull()
    expect(bodyQuery('[data-testid="staging-address"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('refuses an empty name and sends nothing', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper)

    await typeSubdomain('')
    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.createStaging).not.toHaveBeenCalled()
    expect(bodyQuery('[data-testid="staging-domain-error"]')!.textContent).toContain('form.validation.required')
    wrapper.unmount()
  })

  it('still takes a whole domain on an any-domain plan, without the subdomain hint', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper, { plan_settings: { domain_for_staging: { type: 'any_domain' } } })

    const text = bodyQuery('[data-testid="staging-modal"]')!.textContent
    expect(text).toContain('form.label.domain')
    expect(text).not.toContain('form.label.subdomain')
    expect(bodyQuery('[data-testid="staging-address"]')).toBeNull()
    expect(subdomainInput().value).toBe('staging.acme.example.com')
    wrapper.unmount()
  })

  it('skips the disk block (and its request) on a separate hosting account', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper, { server_settings: { force_separate_accounts: true } })

    expect(api.getStagingDiskUsage).not.toHaveBeenCalled()
    expect(bodyQuery('[data-testid="staging-disk"]')).toBeNull()
    wrapper.unmount()
  })

  it('skips the disk block for an app-lite custom project', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper, { type: 'custom' })

    expect(api.getStagingDiskUsage).not.toHaveBeenCalled()
    expect(bodyQuery('[data-testid="staging-disk"]')).toBeNull()
    wrapper.unmount()
  })

  it('shows the billing alert only for a billable staging', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper)
    expect(bodyQuery('[data-testid="staging-billable"]')).toBeNull()

    await openModal(wrapper, { server_settings: { is_staging_billable: true } })
    expect(bodyQuery('[data-testid="staging-billable"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('colors the Cancel label with the grey utility, not the dead V2 class (#42)', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper)

    const label = bodyQuery('[data-testid="staging-cancel"] span.p-2')!
    expect(label.classList.contains('text-gray-darken-1')).toBe(true)
    expect(label.classList.contains('gray--text')).toBe(false)
    wrapper.unmount()
  })

  it('posts the default domain, then alerts, closes and emits created', async () => {
    vi.mocked(api.createStaging).mockResolvedValue({ id: 70 })
    const wrapper = await mountModal()
    await openModal(wrapper)
    const add = vi.spyOn(useAlertsStore(), 'addAlert')

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.createStaging).toHaveBeenCalledWith(7, { domain: 'staging.acme.example.com' })
    expect(add).toHaveBeenCalledWith(expect.objectContaining({ success: true }))
    expect(wrapper.emitted('created')).toEqual([[{ id: 70 }]])
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('puts the same body to retry-staging for a failed copy and emits retried with the copy it replaces', async () => {
    vi.mocked(api.retryStaging).mockResolvedValue({ id: 80 })
    const wrapper = await mountModal()
    await openModal(wrapper, {}, 41)
    const add = vi.spyOn(useAlertsStore(), 'addAlert')

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.retryStaging).toHaveBeenCalledExactlyOnceWith(7, 41, { domain: 'staging.acme.example.com' })
    expect(api.createStaging).not.toHaveBeenCalled()
    expect(add).toHaveBeenCalledWith(expect.objectContaining({ success: true, successMessage: 'notification.instance.modal.staging.create.success' }))
    expect(wrapper.emitted('retried')).toEqual([[{ id: 80 }, 41]])
    expect(wrapper.emitted('created')).toBeUndefined()
    wrapper.unmount()
  })

  it('fills in the failed copy\'s own domain on Try again and sends it to retry-staging', async () => {
    vi.mocked(api.retryStaging).mockResolvedValue({ id: 82 })
    const wrapper = await mountModal()
    await openModal(wrapper, {}, 41, 'stg2.acme.example.com')

    expect(subdomainInput().value).toBe('stg2')
    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.retryStaging).toHaveBeenCalledExactlyOnceWith(7, 41, { domain: 'stg2.acme.example.com' })
    wrapper.unmount()
  })

  it('fills in the failed copy\'s whole domain on an any-domain plan', async () => {
    const wrapper = await mountModal()
    await openModal(wrapper, { plan_settings: { domain_for_staging: { type: 'any_domain' } } }, 41, 'copy.other.example.org')

    expect(subdomainInput().value).toBe('copy.other.example.org')
    wrapper.unmount()
  })

  it('creates a new copy again when opened without a retry id after a retry', async () => {
    vi.mocked(api.createStaging).mockResolvedValue({ id: 81 })
    const wrapper = await mountModal()
    await openModal(wrapper, {}, 41)
    await openModal(wrapper)

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.retryStaging).not.toHaveBeenCalled()
    expect(api.createStaging).toHaveBeenCalledExactlyOnceWith(7, { domain: 'staging.acme.example.com' })
    expect(wrapper.emitted('created')).toEqual([[{ id: 81 }]])
    wrapper.unmount()
  })

  it('keeps the dialog open with the error when the retry fails', async () => {
    vi.mocked(api.retryStaging).mockRejectedValue({ response: { status: 422, data: { message: 'The staging cannot be retried.' } } })
    const wrapper = await mountModal()
    await openModal(wrapper, {}, 41)
    const add = vi.spyOn(useAlertsStore(), 'addAlert')

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(add).toHaveBeenCalledWith({ success: false, errorMessage: 'The staging cannot be retried.' })
    expect(wrapper.emitted('retried')).toBeUndefined()
    expect(bodyQuery('[data-testid="staging-modal"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('sends no domain for a site on panelalpha.online and says the panel assigns one', async () => {
    vi.mocked(api.createStaging).mockResolvedValue({ id: 73 })
    const wrapper = await mountModal()
    await openModal(wrapper, { domain: 'acme.panelalpha.online', url: 'https://acme.panelalpha.online' })

    expect(bodyQuery('[data-testid="staging-domain"]')).toBeNull()
    expect(bodyQuery('[data-testid="staging-assigned-domain"]')).not.toBeNull()

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.createStaging).toHaveBeenCalledWith(7, {})
    wrapper.unmount()
  })

  it('loads the suffix list before opening when the plan converts nested subdomains (audit B2)', async () => {
    vi.mocked(api.createStaging).mockResolvedValue({ id: 71 })
    const wrapper = await mountModal()
    await openModal(wrapper, {
      plan_settings: { domain_for_staging: { type: 'same_domain' }, convert_nested_subdomains_for_staging: true },
    })
    await vi.waitFor(() => expect(bodyQuery('[data-testid="staging-submit"]')).not.toBeNull())

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.createStaging).toHaveBeenCalledWith(7, { domain: 'staging-acme.example.com' })
    wrapper.unmount()
  })

  it('keeps the newer project when an older open still waits for the suffix list', async () => {
    vi.mocked(api.createStaging).mockResolvedValue({ id: 72 })
    const wrapper = await mountModal()
    const open = (wrapper.vm as unknown as { open: (i: ReturnType<typeof toInstanceResource>) => Promise<void> }).open
    const nested = toInstanceResource(raw({ id: 8, plan_settings: { domain_for_staging: { type: 'same_domain' }, convert_nested_subdomains_for_staging: true } }))
    const plain = toInstanceResource(raw({ id: 9 }))

    const first = open(nested)
    const second = open(plain)
    await Promise.all([first, second])
    await flushPromises()

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()
    expect(api.createStaging).toHaveBeenCalledWith(9, expect.objectContaining({ domain: 'staging.acme.example.com' }))
    wrapper.unmount()
  })

  it('offers no Skip Uploads Directory option and sends no skip flag, also when the files do not fit', async () => {
    vi.mocked(api.getStagingDiskUsage).mockResolvedValue({ ...ROOMY, account_limit: 1024 * MB, account_usage: 800 * MB })
    vi.mocked(api.createStaging).mockResolvedValue({})
    const wrapper = await mountModal()
    await openModal(wrapper)

    expect(bodyQuery('[data-testid="staging-skip-uploads"]')).toBeNull()
    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(api.createStaging).toHaveBeenCalledWith(7, expect.not.objectContaining({ skip_uploads_dir: expect.anything() }))
    wrapper.unmount()
  })

  it('shows the error and keeps the dialog open when the request fails', async () => {
    vi.mocked(api.createStaging).mockRejectedValue(new Error('boom'))
    const wrapper = await mountModal()
    await openModal(wrapper)
    const add = vi.spyOn(useAlertsStore(), 'addAlert')

    bodyQuery('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    expect(add).toHaveBeenCalledWith(expect.objectContaining({ success: false }))
    expect(wrapper.emitted('created')).toBeUndefined()
    expect(bodyQuery('[data-testid="staging-modal"]')).not.toBeNull()
    wrapper.unmount()
  })
})

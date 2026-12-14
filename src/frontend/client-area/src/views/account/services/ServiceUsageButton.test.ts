import type { ServiceRow } from './services.types'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import * as planUsageApi from '@/entities/hosting-account/plan-usage.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import ServiceUsageButton from './ServiceUsageButton.vue'

vi.mock('@/entities/hosting-account/plan-usage.api', () => ({ getServerAccountUsage: vi.fn() }))

function row (overrides: Partial<ServiceRow> = {}): ServiceRow {
  return {
    id: 3,
    plan_name: 'Business',
    status: 'active',
    plan_settings: { instance_limit: 5 },
    instances: [],
    instances_count: 0,
    privileges: ['hosting.manage_email'],
    email_server_enabled: true,
    server_accounts: [{ id: 31, domain: 'a.test' }],
    ...overrides,
  }
}

async function mountButton (service: ServiceRow, pages = ['usage', 'containers', 'email-addresses', 'email-forwarders']) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: editionApp('single-server-pro'), user: { hosting: { pages } } } as never)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:rest(.*)*', component: { render: () => h('div') } }],
  })
  await router.push('/services')
  await router.isReady()
  const wrapper = await mountKit(ServiceUsageButton, { props: { service }, global: { plugins: [pinia, router] }, attachTo: document.body })
  await flushPromises()
  return wrapper
}

const modal = () => document.body.querySelector('[data-testid="plan-usage-modal"]')

describe('ServiceUsageButton', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    document.body.innerHTML = ''
    vi.mocked(planUsageApi.getServerAccountUsage).mockResolvedValue({
      data: { disk_usage: { usage: 1024 ** 3, maximum: null }, email_accounts: { usage: 2, maximum: 10 } },
      supported_metrics: { email_accounts: true },
    })
  })

  it('loads nothing until the modal opens', async () => {
    const wrapper = await mountButton(row())

    expect(wrapper.get('[data-testid="services-usage"]').text()).toBe('heading.hosting.usage.title')
    expect(modal()).toBeNull()
    expect(planUsageApi.getServerAccountUsage).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('opens a modal titled with the plan, holding the plan usage of its hosting account', async () => {
    const wrapper = await mountButton(row())

    await wrapper.get('[data-testid="services-usage"]').trigger('click')
    await flushPromises()

    expect(document.body.querySelector('[data-testid="plan-usage-title"]')?.textContent?.trim()).toBe('Business')
    expect(document.body.querySelector('[data-testid="plan-usage-domain"]')?.textContent?.trim()).toBe('a.test')
    expect(planUsageApi.getServerAccountUsage).toHaveBeenCalledWith(31)
    expect(document.body.querySelector('[data-testid="plan-usage-card"]')).not.toBeNull()
    expect(document.body.querySelector('[data-testid="plan-usage-row-email"]')).not.toBeNull()
    expect(document.body.querySelector('[data-testid="plan-usage-row-email-manage"]')?.getAttribute('href')).toBe('/hosting/email-addresses')
    expect(document.body.querySelector('[data-testid="plan-usage-account-selector"]')).toBeNull()
    wrapper.unmount()
  })

  it('offers the account selector only for a plan with several hosting accounts', async () => {
    const wrapper = await mountButton(row({ server_accounts: [{ id: 31, domain: 'a.test' }, { id: 32, domain: 'b.test' }] }))

    await wrapper.get('[data-testid="services-usage"]').trigger('click')
    await flushPromises()

    expect(document.body.querySelector('[data-testid="plan-usage-account-selector"]')).not.toBeNull()
    wrapper.unmount()
  })

  it('links no e-mail row where the frame offers no E-mail Addresses page', async () => {
    const wrapper = await mountButton(row(), ['usage', 'containers'])

    await wrapper.get('[data-testid="services-usage"]').trigger('click')
    await flushPromises()

    expect(document.body.querySelector('[data-testid="plan-usage-row-email"]')).not.toBeNull()
    expect(document.body.querySelector('[data-testid="plan-usage-row-email-manage"]')).toBeNull()
    wrapper.unmount()
  })

  it.each(['plan-usage-x', 'plan-usage-close'])('closes with %s', async testid => {
    const wrapper = await mountButton(row())
    await wrapper.get('[data-testid="services-usage"]').trigger('click')
    await flushPromises();

    (document.body.querySelector(`[data-testid="${CSS.escape(testid)}"]`) as HTMLElement).click()
    await flushPromises()

    expect(modal()).toBeNull()
    wrapper.unmount()
  })
})

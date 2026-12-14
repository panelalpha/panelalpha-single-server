import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import OnboardingZeroDataModal from './OnboardingZeroDataModal.vue'

vi.mock('@/views/onboarding/onboarding.api')
vi.mock('@/shared/realtime/echo-client', () => ({ echoClient: { connection: null } }))

async function mountWith (services: Array<Record<string, unknown>>) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: {}, user: { services } } as never)
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = await mountKit(OnboardingZeroDataModal, { props: { modelValue: true }, attachTo: host, global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

function title (): string | undefined {
  return document.body.querySelector<HTMLElement>('h4')?.textContent?.trim()
}

// The step opens when no service is active. A suspended or cancelled service is not "no plan": the dialog said
// "No Active Plans" and offered to order one, so the client was told the wrong reason.
describe('OnboardingZeroDataModal', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('names a suspended service instead of "no active plans"', async () => {
    const wrapper = await mountWith([{ id: 5, status: 'suspended' }])

    expect(title()).toBe('heading.onboarding.serviceSuspended.title')
    expect(document.body.textContent).not.toContain('heading.onboarding.noPlan')
    wrapper.unmount()
  })

  it('names a cancelled service instead of "no active plans"', async () => {
    const wrapper = await mountWith([{ id: 6, status: 'cancelled' }])

    expect(title()).toBe('heading.onboarding.serviceCancelled.title')
    expect(document.body.textContent).not.toContain('heading.onboarding.noPlan')
    wrapper.unmount()
  })

  it('names the suspension first when one service is suspended and another cancelled', async () => {
    const wrapper = await mountWith([{ id: 6, status: 'cancelled' }, { id: 5, status: 'suspended' }])

    expect(title()).toBe('heading.onboarding.serviceSuspended.title')
    wrapper.unmount()
  })

  it('keeps "no active plans" for a user without any service', async () => {
    const wrapper = await mountWith([])

    expect(title()).toBe('heading.onboarding.noPlan.title')
    expect(document.body.textContent).toContain('heading.onboarding.noPlan.info')
    wrapper.unmount()
  })
})

import type { InstanceResource } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import TopBarTitle from './TopBarTitle.vue'

vi.mock('./SetYourDomainModal.vue', () => ({ default: { template: '<span />' } }))
vi.mock('./TopBarEditableTitle.vue', () => ({ default: { template: '<span />' } }))
vi.mock('@/entities/label/ui/InstanceLabels.vue', () => ({
  default: { name: 'InstanceLabels', emits: ['toggle-filter'], template: '<span data-testid="instance-labels" />' },
}))

function fakeInstance (): InstanceResource {
  return { id: 1, title: 'Blog', url: 'https://blog.example.com', isActive: true, labels: [] } as unknown as InstanceResource
}

describe('TopBarTitle', () => {
  it('shows the URL link with a copy button next to it (legacy TopBarTitle.vue:84)', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper = await mountKit(TopBarTitle, {
      props: { instance: fakeInstance(), fetching: false },
      global: { plugins: [pinia] },
    })

    const group = wrapper.get('.instance-domain-group')
    expect(group.get('[data-testid="instance-url"]').text()).toBe('https://blog.example.com')
    expect(group.find('button.copyButton').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows the access details popup before the URL link of a project with a generated login', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const pointer = { available: true, login_url: null, fields: [{ kind: 'password' }], revealable: true }
    const wrapper = await mountKit(TopBarTitle, {
      props: { instance: { ...fakeInstance(), appCredentials: pointer }, fetching: false },
      global: { plugins: [pinia] },
    })

    const click = new MouseEvent('click', { cancelable: true })
    wrapper.get('[data-testid="instance-url"]').element.dispatchEvent(click)

    expect(click.defaultPrevented).toBe(true)
    expect(useAccessDetailsPopupStore().target).toEqual({ instanceId: 1, pointer })
    wrapper.unmount()
  })

  it('has no key button for the access details', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const pointer = { available: true, login_url: null, fields: [{ kind: 'password' }], revealable: true }
    const wrapper = await mountKit(TopBarTitle, {
      props: { instance: { ...fakeInstance(), appCredentials: pointer }, fetching: false },
      global: { plugins: [pinia] },
    })

    expect(wrapper.find('[data-testid="instance-access-details"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('opens /projects filtered by a clicked label', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
    await router.push('/instances/1/general')
    const wrapper = await mountKit(TopBarTitle, {
      props: { instance: fakeInstance(), fetching: false },
      global: { plugins: [pinia, router] },
    })

    wrapper.findComponent({ name: 'InstanceLabels' }).vm.$emit('toggle-filter', { title: 'Prod', color: '#ff0000' })

    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/projects'))
    expect(router.currentRoute.value.query).toEqual({ label: 'Prod', label_color: '#ff0000' })
    wrapper.unmount()
  })

  it('opens /projects on a single-server panel', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    useSessionStore().home = { app: { single_server: { active: true } }, user: {} } as never
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
    await router.push('/projects/1/general')
    const wrapper = await mountKit(TopBarTitle, {
      props: { instance: fakeInstance(), fetching: false },
      global: { plugins: [pinia, router] },
    })

    wrapper.findComponent({ name: 'InstanceLabels' }).vm.$emit('toggle-filter', { title: 'VIP' })
    await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/projects?label=VIP'))
    wrapper.unmount()
  })
})

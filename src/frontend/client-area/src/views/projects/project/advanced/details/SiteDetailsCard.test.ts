import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { mountKit } from '@/test/mount-kit'
import SiteDetailsCard from './SiteDetailsCard.vue'

// The Site URL row of Advanced > Details: a click shows the access details popup first when the app has a generated login.

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 4,
    type: 'custom',
    name: 'Notes',
    url: 'https://notes.example.com',
    domain: 'notes.example.com',
    status: 'active',
    labels: [],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    created_at: '2026-01-01T00:00:00.000Z',
    ...overrides,
  }
}

async function urlClick (overrides: Partial<RawInstance> = {}): Promise<{ prevented: boolean, open: boolean }> {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(SiteDetailsCard, { props: { instance: toInstanceResource(raw(overrides)), loading: false }, global: { plugins: [pinia] } })
  const link = wrapper.findAll('a').find(anchor => anchor.text() === 'https://notes.example.com')!.element
  let prevented = false
  link.addEventListener('click', event => {
    prevented = event.defaultPrevented
    // jsdom does not open the tab; stop it from trying.
    event.preventDefault()
  })
  link.dispatchEvent(new MouseEvent('click', { cancelable: true }))
  const open = useAccessDetailsPopupStore().open
  wrapper.unmount()
  return { prevented, open }
}

describe('SiteDetailsCard site URL', () => {
  it('shows the access details popup before the site of an app with a generated login', async () => {
    const appLogin = { available: true, login_url: null, fields: [{ kind: 'username' }], revealable: true, dismissed: false }
    expect(await urlClick({ app_credentials: appLogin })).toEqual({ prevented: true, open: true })
  })

  it('follows the link of a site without one', async () => {
    expect(await urlClick()).toEqual({ prevented: false, open: false })
  })
})

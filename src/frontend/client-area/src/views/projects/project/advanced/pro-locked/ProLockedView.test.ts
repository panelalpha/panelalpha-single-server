import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { startUpgrade } from '@/entities/hub/hub.api'
import { resetAppEvents } from '@/shared/events/app-events'
import { PRICING_URL } from '@/shared/pro-features/pro-features'
import { mountKit } from '@/test/mount-kit'
import ProLockedView from './ProLockedView.vue'

vi.mock('@/entities/hub/hub.api', () => ({
  startUpgrade: vi.fn(),
}))

const width = window.innerWidth

// The API client is axios, which uses XHR in jsdom, and the test setup has no request guard: "no API call" is asserted below with a spy on XHR.
const HEADERS = {
  dns: ['table.header.name', 'table.header.ttl', 'table.header.type', 'table.header.value', 'table.header.actions'],
  email: ['table.header.email', 'table.header.usageQuota', 'table.header.updated', 'table.header.actions'],
} as const

const TEXTS = {
  dns: {
    title: 'DNS Zone',
    card: 'DNS Zone is available in Pro and Business',
    text: 'Edit the DNS records of your domains here, without going to your DNS provider. Everything you use in Community keeps working.',
  },
  email: {
    title: 'Email Accounts',
    card: 'Email Accounts is available in Pro and Business',
    text: 'Create mailboxes for your domains. Community sends outgoing mail only. Everything you use in Community keeps working.',
  },
} as const

describe('ProLockedView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    resetAppEvents()
    window.innerWidth = 1600
  })

  afterEach(() => {
    window.innerWidth = width
  })

  for (const feature of ['dns', 'email'] as const) {
    describe(`locked ${feature} page`, () => {
      it('shows the page title, the real headers in order and 8 rows of grey bars', async () => {
        const wrapper = await mountKit(ProLockedView, { props: { feature } })

        expect(wrapper.text()).toContain(TEXTS[feature].title)
        expect(wrapper.findAll('.custom-sort__item').map(cell => cell.text())).toEqual([...HEADERS[feature]])
        const rows = wrapper.findAll('tr').filter(row => row.find('.table-preview__bone').exists())
        expect(rows).toHaveLength(8)
        const columns = HEADERS[feature].length
        for (const row of rows) {
          const cells = row.findAll('td')
          expect(cells).toHaveLength(columns)
          for (const cell of cells) {
            expect(cell.find('.table-preview__bone').exists()).toBe(true)
          }
        }
      })

      it('keeps the table out of the tab order and the reading order', async () => {
        const wrapper = await mountKit(ProLockedView, { props: { feature } })

        const table = wrapper.get('.table-preview__table')
        expect(table.attributes('inert')).toBeDefined()
        expect(table.attributes('aria-hidden')).toBe('true')
        expect(wrapper.get('[data-testid="pro-locked-page"]').exists()).toBe(true)
      })

      it('makes no API call and does not leak the instance prop into the page', async () => {
        const open = vi.spyOn(XMLHttpRequest.prototype, 'open')
        try {
          // `AdvancedView` passes `instance` to every child page.
          const wrapper = await mountKit(ProLockedView, { props: { feature }, attrs: { instance: {} } })
          await wrapper.vm.$nextTick()

          expect(open).not.toHaveBeenCalled()
          expect(wrapper.attributes('instance')).toBeUndefined()
        } finally {
          open.mockRestore()
        }
      })

      it('shows the card title and text', async () => {
        const wrapper = await mountKit(ProLockedView, { props: { feature } })

        const card = wrapper.get('.table-preview__card')
        expect(card.text()).toContain(TEXTS[feature].card)
        expect(card.text()).toContain(TEXTS[feature].text)
        expect(card.get('[data-testid="pro-locked-upgrade"]').text()).toBe('Upgrade')
      })

      it('shows bars on the 8 cards below 976px', async () => {
        window.innerWidth = 500
        const wrapper = await mountKit(ProLockedView, { props: { feature } })

        expect(wrapper.findAll('.custom-sort__item')).toHaveLength(0)
        const cards = wrapper.findAll('.table-preview__table .mobile-table-item')
        expect(cards).toHaveLength(8)
        for (const card of cards) {
          expect(card.findAll('.table-preview__bone').length).toBeGreaterThanOrEqual(HEADERS[feature].length - 1)
        }
      })
    })
  }

  it('goes to the order from "Upgrade"', async () => {
    vi.mocked(startUpgrade).mockReturnValue(new Promise(() => {}))
    const wrapper = await mountKit(ProLockedView, { props: { feature: 'dns' } })

    await wrapper.get('[data-testid="pro-locked-upgrade"]').trigger('click')

    expect(startUpgrade).toHaveBeenCalledTimes(1)
  })

  it('links "Compare Plans" to the pricing page in a new tab', async () => {
    const wrapper = await mountKit(ProLockedView, { props: { feature: 'email' } })

    const link = wrapper.get('[data-testid="pro-locked-compare"]')
    expect(link.attributes('href')).toBe(PRICING_URL)
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toBe('noopener noreferrer')
    expect(link.text()).toBe('Compare Plans')
  })
})

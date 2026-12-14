import type { DnsRecord } from './hosting.types'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { COPY_RESET_DELAY } from '@/shared/ui/buttons/use-copy-text'
import { mountKit } from '@/test/mount-kit'
import RecordConfiguration from './RecordConfiguration.vue'

const spfRecords: DnsRecord[] = [{ name: 'example.com', type: 'TXT', value: 'v=spf1 -all' }]
const dkimRecords: DnsRecord[] = [{ name: 'default._domainkey.example.com', type: 'TXT', value: 'v=DKIM1; p=KEY' }]

describe('RecordConfiguration', () => {
  const writeText = vi.fn<(text: string) => Promise<void>>()

  beforeEach(() => {
    writeText.mockReset()
    writeText.mockResolvedValue(undefined)
    // Only the clipboard: Vuetify reads the rest of `navigator` when it is created.
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
  })

  afterEach(() => {
    vi.useRealTimers()
    Reflect.deleteProperty(navigator, 'clipboard')
  })

  it('renders the SPF and DKIM boxes with their records and verdict labels', async () => {
    const wrapper = await mountKit(RecordConfiguration, {
      props: { spfRecords, dkimRecords, spfConfigured: true, dkimConfigured: false },
    })
    expect(wrapper.get('.record-configuration-modal').exists()).toBe(true)
    expect(wrapper.get('h6').text()).toContain('heading.hosting.emailAddress.modal.show.spfdkimConfig')

    const boxes = wrapper.findAll('.record-box')
    expect(boxes).toHaveLength(2)
    expect(boxes[0]!.get('.record-label').classes()).toContain('configured')
    expect(boxes[1]!.get('.record-label').classes()).toContain('failed')
    expect(boxes[1]!.get('.record-box-list').text()).toContain('v=DKIM1; p=KEY')
    expect(boxes[1]!.get('.record-box-list').text()).toContain('general.name')
    wrapper.unmount()
  })

  it('shows the no-records text for an empty list', async () => {
    const wrapper = await mountKit(RecordConfiguration, {
      props: { spfRecords: [], dkimRecords: [], spfConfigured: true, dkimConfigured: true },
    })
    const empty = wrapper.findAll('.well')
    expect(empty).toHaveLength(2)
    expect(empty[0]!.text()).toBe('message.emptyTable.noRecords')
    expect(empty[1]!.text()).toBe('message.emptyTable.noRecords')
    expect(wrapper.find('.record-box-list').exists()).toBe(false)
    wrapper.unmount()
  })

  it('copies the value of a record on click', async () => {
    const wrapper = await mountKit(RecordConfiguration, {
      props: { spfRecords, dkimRecords, spfConfigured: true, dkimConfigured: true },
    })
    // The SPF record lists name, type and value: the third item is the value.
    await wrapper.findAll('.record-box-list-item')[2]!.trigger('click')
    await wrapper.vm.$nextTick()

    expect(writeText).toHaveBeenCalledWith('v=spf1 -all')
    wrapper.unmount()
  })

  it('emits close from the close button and from Cancel', async () => {
    vi.useFakeTimers()
    const wrapper = await mountKit(RecordConfiguration, {
      props: { spfRecords, dkimRecords, spfConfigured: true, dkimConfigured: true },
    })
    const buttons = wrapper.findAll('button')
    await buttons[0]!.trigger('click')
    await buttons.at(-1)!.trigger('click')

    expect(wrapper.emitted('close')).toHaveLength(2)
    vi.advanceTimersByTime(COPY_RESET_DELAY)
    wrapper.unmount()
  })

  describe('mail DNS sections', () => {
    const dmarcRecords: DnsRecord[] = [{ name: '_dmarc.example.com', type: 'TXT', value: 'v=DMARC1; p=none' }]
    const mxRecords: DnsRecord[] = [{ name: 'example.com', type: 'MX' } as DnsRecord]

    it('shows only SPF and DKIM when no DMARC and MX list is passed (the E-mail pages)', async () => {
      const wrapper = await mountKit(RecordConfiguration, { props: { spfRecords, dkimRecords, spfConfigured: true, dkimConfigured: true } })

      expect(wrapper.findAll('.record-box')).toHaveLength(2)
      expect(wrapper.find('.record-label.wrong').exists()).toBe(false)
      wrapper.unmount()
    })

    it('adds DMARC and MX after DKIM, and shows each of the three states', async () => {
      const wrapper = await mountKit(RecordConfiguration, {
        props: {
          spfRecords,
          dkimRecords,
          dmarcRecords,
          mxRecords,
          states: { spf: 'ok', dkim: 'missing', dmarc: 'wrong', mx: 'ok' },
        },
      })

      const boxes = wrapper.findAll('.record-box')
      expect(boxes.map(box => box.get('h5 span').text())).toEqual([
        'heading.hosting.emailAddress.emailDomain.record.spf',
        'heading.hosting.emailAddress.emailDomain.record.dkim',
        'heading.hosting.emailAddress.emailDomain.record.dmarc',
        'heading.hosting.emailAddress.emailDomain.record.mx',
      ])
      expect(boxes[0]!.get('.record-label').classes()).toContain('configured')
      expect(boxes[1]!.get('.record-label').classes()).toContain('failed')
      expect(boxes[2]!.get('.record-label').classes()).toContain('wrong')
      expect(boxes[2]!.get('.record-label').text()).toBe('heading.hosting.emailAddress.emailDomain.record.wrong')
      expect(boxes[3]!.get('.record-label').classes()).toContain('configured')
      expect(boxes[2]!.get('.record-box-list').text()).toContain('v=DMARC1; p=none')
      wrapper.unmount()
    })

    it('shows a note under the description, a title and a message of the caller', async () => {
      const wrapper = await mountKit(RecordConfiguration, {
        props: { spfRecords, dkimRecords, dmarcRecords, mxRecords, notes: { dmarc: 'Two records.' }, title: 'Mail DNS', message: 'About <b>example.com</b>' },
      })

      expect(wrapper.get('[data-testid="record-note-dmarc"]').text()).toBe('Two records.')
      expect(wrapper.find('[data-testid="record-note-spf"]').exists()).toBe(false)
      expect(wrapper.get('h6').text()).toContain('Mail DNS')
      expect(wrapper.text()).toContain('About example.com')
      wrapper.unmount()
    })

    it('shows a loader instead of the sections while loading, and the error without sections', async () => {
      const loading = await mountKit(RecordConfiguration, { props: { spfRecords, dkimRecords, loading: true } })
      expect(loading.find('[data-testid="record-configuration-loading"]').exists()).toBe(true)
      expect(loading.findAll('.record-box')).toHaveLength(0)
      loading.unmount()

      const failed = await mountKit(RecordConfiguration, { props: { error: 'The server cannot be reached.' } })
      expect(failed.findAll('.record-box')).toHaveLength(0)
      expect(failed.text()).toContain('The server cannot be reached.')
      failed.unmount()
    })
  })
})

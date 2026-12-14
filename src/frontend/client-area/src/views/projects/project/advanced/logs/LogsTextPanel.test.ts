import i18next from 'i18next'
import { afterEach, describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import LogsTextPanel from './LogsTextPanel.vue'

describe('LogsTextPanel', () => {
  afterEach(() => {
    // Back to the empty bundle mountKit starts with (t(key) === key).
    i18next.removeResourceBundle('en', 'translation')
    i18next.addResourceBundle('en', 'translation', {})
  })

  it('says how many lines of the log it shows, not a fixed 100 entries', async () => {
    await mountKit(LogsTextPanel, { props: { text: '' } })
    i18next.addResource('en', 'translation', 'notification.instance.advanced.logs.shownLines_one', '{{count}} line shown')
    i18next.addResource('en', 'translation', 'notification.instance.advanced.logs.shownLines_other', '{{count}} lines shown')

    const three = await mountKit(LogsTextPanel, { props: { text: 'PHP Notice: one\nPHP Notice: two\nPHP Notice: three\n' } })
    const one = await mountKit(LogsTextPanel, { props: { text: 'PHP Notice: one\r\n' } })

    expect(three.get('.logs-info-row__text').text()).toContain('3 lines shown')
    expect(one.get('.logs-info-row__text').text()).toContain('1 line shown')
  })
})

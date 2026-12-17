import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import LogsNoData from './LogsNoData.vue'

describe('LogsNoData', () => {
  it('paints the inline svg with the illustration theme variables only', async () => {
    const wrapper = await mountKit(LogsNoData, { props: { title: 'Title', description: 'Description' } })
    const svg = wrapper.find('svg')
    expect(svg.exists()).toBe(true)
    const html = svg.html()
    expect(html).not.toContain('#')
    expect(html).not.toMatch(/(fill|stroke)="white"/i)
    // No background blob here, so lighten2 is not used.
    for (const name of ['lighten1', 'lighten3', 'darken1', 'darken2']) {
      expect(html).toContain(`var(--v-illustrations-${name})`)
    }
    wrapper.unmount()
  })
})

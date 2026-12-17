import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import NoDataTableLogs from './NoDataTableLogs.vue'

describe('NoDataTableLogs', () => {
  it('paints the svg with the illustration theme variables only', async () => {
    const wrapper = await mountKit(NoDataTableLogs)
    expect(wrapper.element.tagName.toLowerCase()).toBe('svg')
    const html = wrapper.html()
    expect(html).not.toContain('#')
    expect(html).not.toMatch(/(fill|stroke)="white"/i)
    for (const name of ['lighten1', 'lighten2', 'lighten3', 'darken1', 'darken2']) {
      expect(html).toContain(`var(--v-illustrations-${name})`)
    }
    wrapper.unmount()
  })
})

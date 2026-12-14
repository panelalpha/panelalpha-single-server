// The tab strips that overflow on a phone (the project tabs, the Advanced sub-nav, the page tabs and the Logs tabs). They stopped
// anywhere, so the tab beside the left arrow was cut mid-word ("counts" of SFTP Accounts, "tics" of Statistics). The Logs strip had no
// arrows at all, and its last tab, Webserver Logs, sat outside a 390 px screen. Every strip shows the arrows and snaps to whole tabs.
// The left fade is dropped while both arrows work: there the first tab is whole, and a fade would only dim it.
// jsdom applies no stylesheet and does not scroll, so this guard reads the templates and the global tab styles.
// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const src = resolve(__dirname, '../../..')

const STRIPS = {
  'project tabs': 'views/projects/project/topbar/InstanceTopBarTabs.vue',
  'Advanced sub-nav': 'shared/ui/sidebar/PagesSidebar.vue',
  'page tabs': 'shared/ui/page-frame/PageFrame.vue',
  'Logs tabs': 'views/projects/project/advanced/logs/LogsView.vue',
} as const

/** The opening `<v-tabs …>` tag of a template (attributes on any number of lines; a quoted value may hold a `>`). */
function tabsTag (file: string): string {
  return /<v-tabs\b(?:[^>"]|"[^"]*")*>/.exec(readFileSync(resolve(src, file), 'utf8'))?.[0] ?? ''
}

describe('tab strips on a phone', () => {
  it.each(Object.entries(STRIPS))('the %s show the arrows and snap to whole tabs', (_name, file) => {
    const tag = tabsTag(file)
    expect(tag).toMatch(/\sshow-arrows[\s>]/)
    expect(tag).toMatch(/\sscroll-snap="start"/)
  })

  it('fades only the right side of a snapping strip while both arrows work', () => {
    const styles = readFileSync(resolve(__dirname, '_tabs.scss'), 'utf8')
    const rule = /&\.v-slide-group--snap \.v-slide-group__prev:not\(\.v-slide-group__prev--disabled\) \+ \.v-slide-group__container:has\(\+ \.v-slide-group__next:not\(\.v-slide-group__next--disabled\)\) \{([^}]*)\}/.exec(styles)?.[1] ?? ''
    expect(rule).toMatch(/mask-image:\s*linear-gradient\(to left, transparent 0, #000 48px\);/)
  })
})

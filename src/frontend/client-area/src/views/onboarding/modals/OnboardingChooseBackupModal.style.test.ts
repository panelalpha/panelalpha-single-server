// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const source = readFileSync(resolve(__dirname, 'OnboardingChooseBackupModal.vue'), 'utf8')

describe('OnboardingChooseBackupModal: the list and the footer', () => {
  it('scrolls the list within 360px and leaves room for the focus ring', () => {
    const list = source.match(/\.choose-backup__list \{([^}]*)\}/)
    expect(list).not.toBeNull()
    const rule = list![1]
    expect(rule).toMatch(/max-height: 360px;/)
    expect(rule).toMatch(/overflow-y: auto;/)
    expect(rule).toMatch(/padding: 4px;/)
    expect(rule).toMatch(/margin: -4px;/)
  })

  it('puts its own class on the step footer', () => {
    expect(source).toMatch(/<OnboardingStepFooter[^>]*class="choose-backup__footer"/)
  })

  it('keeps the footer at the bottom of the scrolling dialog at every width, on the card background', () => {
    const footer = source.match(/\.choose-backup__footer \{([^}]*)\}/)
    expect(footer).not.toBeNull()
    const rule = footer![1]
    expect(rule).toMatch(/position: sticky;/)
    expect(rule).toMatch(/bottom: -48px;/)
    expect(rule).toMatch(/background: rgb\(var\(--v-theme-surface\)\);/)
    // Not inside a media query: no `@media` block opens before the rule.
    const style = source.slice(source.indexOf('<style'))
    const before = style.slice(0, style.indexOf('.choose-backup__footer {'))
    expect(before).not.toMatch(/@media/)
  })
})

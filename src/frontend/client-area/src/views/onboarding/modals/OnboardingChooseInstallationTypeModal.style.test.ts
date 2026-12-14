// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const source = readFileSync(resolve(__dirname, 'OnboardingChooseInstallationTypeModal.vue'), 'utf8')

describe('OnboardingChooseInstallationTypeModal: the footer on a phone', () => {
  // At 375x812 the stacked footer (under 550px) started below the fold under the type cards, so the first step of the create
  // wizard showed neither Continue nor Cancel until the dialog was scrolled.
  it('puts its own class on the step footer', () => {
    expect(source).toMatch(/<OnboardingStepFooter[^>]*class="installation-type__footer"/)
  })

  it('keeps the footer at the bottom of the scrolling dialog on a phone and on a short screen, on the card background', () => {
    const narrow = source.match(/@media \(max-width: 549px\), \(max-height: 799px\) \{\s*\.installation-type__footer \{([^}]*)\}/)
    expect(narrow).not.toBeNull()
    const rule = narrow![1]
    expect(rule).toMatch(/position: sticky;/)
    expect(rule).toMatch(/bottom: 0;/)
    expect(rule).toMatch(/background: rgb\(var\(--v-theme-surface\)\);/)
  })

  it('drops the dialog box bottom padding where the footer is sticky, so it sticks to the screen edge', () => {
    expect(source).toMatch(/<OnboardingDialog[^>]*content-class="installation-type__dialog"/)
    const media = source.match(/@media \(max-width: 549px\), \(max-height: 799px\) \{([\s\S]*?)\n {2}\}/)
    expect(media).not.toBeNull()
    expect(media![1]).toMatch(/:global\(\.v-dialog > \.v-overlay__content\.installation-type__dialog\.installation-type__dialog\) \{\s*padding-bottom: 0;/)
  })

  it('sets the compact row padding on the cards and the 8px gap on the list', () => {
    const card = source.match(/\.installation-type__card \{([^}]*)\}/)
    expect(card).not.toBeNull()
    expect(card![1]).toMatch(/--checkbox-big-padding-y: 12px;/)
    expect(card![1]).toMatch(/--checkbox-big-padding-x: 16px;/)

    const list = source.match(/\.installation-type__list \{([^}]*)\}/)
    expect(list).not.toBeNull()
    expect(list![1]).toMatch(/--choice-card-grid-gap: 8px;/)
  })
})

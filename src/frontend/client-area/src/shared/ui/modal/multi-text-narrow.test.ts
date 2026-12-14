// Contract test: the multiText row (the cron expression's five inputs) fits a 375 px dialog. jsdom has no layout, so the
// narrow-screen rule is read from the component: below `sm` the gaps and the field padding shrink, and the row carries the
// class the rule targets.
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const SOURCE = readFileSync(join(import.meta.dirname, 'BasicModalField.vue'), 'utf8')

describe('BasicModalField multiText at a narrow width', () => {
  it('marks the multiText row with the class the narrow rule targets', () => {
    const row = SOURCE.slice(SOURCE.indexOf('field.type === \'multiText\''), SOURCE.indexOf('<validated-text-field', SOURCE.indexOf('field.type === \'multiText\'')))
    expect(row).toContain('multi-text-group')
  })

  it('shrinks the gaps and the input padding below sm', () => {
    const narrow = SOURCE.slice(SOURCE.indexOf('@media (max-width: 599.98px)'))
    expect(SOURCE).toContain('@media (max-width: 599.98px)')
    expect(narrow).toMatch(/\.multi-text-group \.v-input \+ \.v-input \{\s*margin-left: [0-8]px;/)
    expect(narrow).toMatch(/\.multi-text-group :deep\(\.v-field__input\) \{[^}]*padding-inline: (?:0|[0-4]px);/)
  })

  it('shrinks the field padding on .v-field, where the legacy 12 px lives, with a stronger selector than that rule', () => {
    // src/app/styles/legacy/_inputs.scss: `.v-input .v-input__control .v-field:not(--underlined):not(--plain) { padding-inline: 12px }`
    const legacy = readFileSync(join(import.meta.dirname, '../../../app/styles/legacy/_inputs.scss'), 'utf8')
    expect(legacy).toMatch(/&:not\(\.v-field--variant-underlined\):not\(\.v-field--variant-plain\) \{\s*padding-inline: 12px;/)
    const narrow = SOURCE.slice(SOURCE.indexOf('@media (max-width: 599.98px)'))
    expect(narrow).toMatch(/\.multi-text-group :deep\(\.v-input \.v-input__control \.v-field:not\(\.v-field--variant-underlined\):not\(\.v-field--variant-plain\)\) \{\s*padding-inline: [0-4]px;/)
  })
})
